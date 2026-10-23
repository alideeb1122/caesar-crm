// Manual finance resend card (D-186/D-187). The server decides everything: this script sends one command with a secure
// submission key, keeps that exact payload while its outcome is unknown and reloads to read the real status. Messages are
// the page's own translations, always set as text; the response body is never shown or inserted.
(() => {
    'use strict';

    const TIMEOUT = 20000;
    const RELOAD_AFTER = 2500;
    const REASON_MAX = 1000;

    /** 16–64 letters, digits and hyphens, as the command requires; null when the browser has no secure random source. */
    function newKey() {
        const crypto = window.crypto;
        if (crypto && typeof crypto.randomUUID === 'function') {
            return crypto.randomUUID();
        }
        if (crypto && typeof crypto.getRandomValues === 'function') {
            return Array.from(crypto.getRandomValues(new Uint8Array(20)), (byte) => byte.toString(16).padStart(2, '0')).join('');
        }
        return null;
    }

    function init(form) {
        const find = (selector) => form.querySelector(selector);
        const start = find('[data-retry-start]');
        const confirmBox = find('[data-retry-confirm]');
        const confirmButton = find('[data-retry-confirm-button]');
        const cancel = find('[data-retry-cancel]');
        const progress = find('[data-retry-progress]');
        const result = find('[data-retry-result]');
        const message = find('[data-retry-message]');
        const again = find('[data-retry-again]');
        const warning = find('[data-retry-reload-warning]');
        const token = find('input[name="_token"]');
        const reason = find('textarea[name="reason"]');
        const reasonError = find('[data-retry-reason-error]');
        const endpoint = form.getAttribute('data-endpoint');
        let messages;
        try {
            messages = JSON.parse(form.getAttribute('data-messages'));
        } catch {
            return;
        }
        if (![start, confirmBox, confirmButton, cancel, progress, result, message, again, warning, token].every(Boolean) || !endpoint
            || (reason && !reasonError) || typeof window.fetch !== 'function' || newKey() === null) {
            return; // The button stays disabled, as without JavaScript.
        }

        // The exact payload of a command whose outcome is unknown; kept only in memory, never in storage or the URL.
        let pending = null;
        let busy = false;
        // After acceptance or a known refusal only a page refresh (the server's state) can lead to another command.
        let closed = false;

        const lock = (locked) => {
            start.disabled = locked;
            if (reason) {
                reason.readOnly = locked;
            }
        };
        const show = (kind, key) => {
            progress.hidden = true;
            form.removeAttribute('aria-busy');
            result.className = `alert alert-${kind} mt-3 mb-0`;
            message.textContent = messages[key] || messages.refused;
            result.hidden = false;
            result.focus();
        };
        const clearReasonError = () => {
            if (reason) {
                reason.classList.remove('is-invalid');
                reason.removeAttribute('aria-invalid');
                reasonError.textContent = '';
            }
        };
        const reasonInvalid = () => {
            pending = null;
            busy = false;
            progress.hidden = true;
            form.removeAttribute('aria-busy');
            confirmBox.hidden = true;
            lock(false);
            reason.classList.add('is-invalid');
            reason.setAttribute('aria-invalid', 'true');
            reasonError.textContent = messages.reason_invalid;
            reason.focus();
        };
        // A refusal now cannot resolve an earlier lost reply: refresh before considering another command.
        const refused = (key) => {
            pending = null;
            busy = false;
            closed = true;
            again.hidden = true;
            warning.hidden = true;
            show(key === 'state_changed' ? 'warning' : 'danger', key);
        };
        // Unknown outcome: the same key and reason stay frozen and can only be sent again unchanged.
        const uncertain = () => {
            busy = false;
            again.hidden = false;
            again.disabled = false;
            warning.hidden = false;
            show('warning', 'uncertain');
        };
        const accepted = (replayed) => {
            pending = null;
            closed = true;
            again.hidden = true;
            warning.hidden = true;
            start.hidden = true;
            show('info', replayed ? 'replayed' : 'accepted');
            window.setTimeout(() => window.location.reload(), RELOAD_AFTER);
        };

        async function send() {
            lock(true);
            confirmBox.hidden = true;
            again.disabled = true;
            result.hidden = true;
            progress.hidden = false;
            form.setAttribute('aria-busy', 'true');
            const body = new URLSearchParams();
            body.set('_token', token.value);
            body.set('idempotency_key', pending.key);
            if (pending.reason !== null) {
                body.set('reason', pending.reason);
            }
            const controller = typeof window.AbortController === 'function' ? new window.AbortController() : null;
            let timer;
            let status;
            let data;
            try {
                // The whole exchange, body included, races the timeout: a reply whose body never finishes is uncertain too.
                ({ status, data } = await Promise.race([
                    window.fetch(endpoint, {
                        method: 'POST', body, credentials: 'same-origin', cache: 'no-store', signal: controller ? controller.signal : undefined,
                        headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                    }).then(async (response) => ({ status: response.status, data: await response.json().catch(() => null) })),
                    new Promise((resolve, reject) => {
                        timer = window.setTimeout(() => {
                            if (controller) {
                                controller.abort();
                            }
                            reject(new Error('timeout'));
                        }, TIMEOUT);
                    }),
                ]));
            } catch {
                uncertain();
                return;
            } finally {
                window.clearTimeout(timer);
            }
            if (status === 200) {
                if (data && typeof data.replayed === 'boolean' && Number.isInteger(data.id)) {
                    accepted(data.replayed);
                } else {
                    uncertain();
                }
            } else if (status === 422) {
                const errors = data && typeof data.errors === 'object' && data.errors !== null ? data.errors : {};
                if (reason && Object.prototype.hasOwnProperty.call(errors, 'reason')) {
                    reasonInvalid();
                } else {
                    refused(Object.prototype.hasOwnProperty.call(errors, 'notification') ? 'state_changed' : 'refused');
                }
            } else if (status === 401 || status === 419) {
                refused('signed_out');
            } else if (status === 403 || status === 404) {
                refused('forbidden');
            } else {
                uncertain();
            }
        }

        // The form never navigates: only the buttons below send, and only as JSON.
        form.addEventListener('submit', (event) => event.preventDefault());
        start.addEventListener('click', () => {
            if (busy || pending || closed) {
                return;
            }
            clearReasonError();
            if (reason) {
                const value = reason.value;
                if (value.trim() === '' || value.length > REASON_MAX) {
                    reasonInvalid();
                    return;
                }
            }
            lock(true);
            confirmBox.hidden = false;
            confirmButton.focus();
        });
        cancel.addEventListener('click', () => {
            if (busy || closed) {
                return;
            }
            confirmBox.hidden = true;
            lock(false);
            start.focus();
        });
        confirmButton.addEventListener('click', () => {
            if (busy || pending || closed) {
                return;
            }
            busy = true;
            pending = { key: newKey(), reason: reason ? reason.value : null };
            send();
        });
        again.addEventListener('click', () => {
            if (busy || !pending) {
                return;
            }
            busy = true;
            send();
        });
        start.disabled = false;
    }

    document.querySelectorAll('form[data-finance-retry]').forEach(init);
})();
