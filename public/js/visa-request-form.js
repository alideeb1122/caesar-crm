(() => {
    'use strict';
    // Progressive upload for the visa request form. Without this script the same form posts natively.
    // The form has no data-busy-form, so the shared form-feedback.js never handles it.
    // The DOM, the selected File objects and the server-issued key stay untouched after any failure; nothing is resent automatically.
    if (typeof XMLHttpRequest !== 'function' || typeof FormData !== 'function') return;
    const forms = document.querySelectorAll('form[data-visa-request-form]');
    for (const form of forms) {
        const messages = JSON.parse(form.dataset.messages || '{}');
        const button = form.querySelector('[data-submit-button]');
        const label = form.querySelector('[data-submit-label]');
        const spinner = form.querySelector('[data-submit-spinner]');
        const icon = form.querySelector('[data-submit-icon]');
        const status = form.querySelector('[data-submit-status]');
        const progress = form.querySelector('[data-upload-progress]');
        const bar = form.querySelector('[data-upload-bar]');
        const text = form.querySelector('[data-upload-text]');
        // This page's own elements by id: the shared shell may render another generic summary earlier in the document.
        const summary = document.getElementById('request-error-summary');
        const alertBox = document.getElementById('request-form-alert');
        if (!button || !label || !spinner || !status || !progress || !bar || !text || !summary || !alertBox) continue;
        const list = summary.querySelector('[data-error-list]');
        const intro = summary.querySelector('[data-error-intro]');
        const containers = Array.from(form.querySelectorAll('[data-error-for]'));
        const idleLabel = label.textContent;
        let busy = false;
        let sessionExpired = false;
        const sessionPanel = form.querySelector('[data-session-panel]');
        const renewButton = form.querySelector('[data-session-renew]');

        const size = bytes => bytes >= 1048576 ? (bytes / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.ceil(bytes / 1024)) + ' KB';
        const setBusy = value => {
            busy = value;
            button.disabled = value || sessionExpired;
            label.textContent = value ? button.dataset.busyLabel : idleLabel;
            status.textContent = value ? button.dataset.busyLabel : '';
            spinner.hidden = !value;
            if (icon) value ? icon.setAttribute('hidden', '') : icon.removeAttribute('hidden');
            value ? form.setAttribute('aria-busy', 'true') : form.removeAttribute('aria-busy');
        };
        const control = container => document.getElementById(container.dataset.errorTarget);
        const clearErrors = () => {
            for (const container of containers) {
                container.textContent = '';
                container.hidden = true;
                const field = control(container);
                if (field && field.matches && field.matches('input, select, textarea')) {
                    field.setAttribute('aria-invalid', 'false');
                    field.classList.remove('is-invalid');
                }
            }
            list.textContent = '';
            summary.hidden = true;
            alertBox.hidden = true;
            alertBox.textContent = '';
            if (sessionPanel && !sessionExpired) sessionPanel.hidden = true;
        };
        const showAlert = message => {
            alertBox.textContent = message;
            alertBox.hidden = false;
            alertBox.focus();
        };
        const showSession = () => {
            if (!sessionPanel || !renewButton) { showAlert(messages.session); return; }
            sessionExpired = true;
            button.disabled = true;
            sessionPanel.hidden = false;
            sessionPanel.classList.remove('alert-info');
            sessionPanel.classList.add('alert-warning');
            sessionPanel.querySelector('[data-session-message]').textContent = messages.session;
            sessionPanel.querySelector('[data-session-actions]').hidden = false;
            alertBox.hidden = true;
            const warning = document.getElementById('idle-warning');
            if (warning) warning.hidden = true;
        };
        if (sessionPanel && renewButton) {
            document.addEventListener('workspace:session-expired', event => { event.preventDefault(); showSession(); });
            renewButton.addEventListener('click', async () => {
                renewButton.disabled = true;
                try {
                    // Explicit action after signing in again. Only the CSRF token changes, never the draft, files or command key.
                    const response = await fetch(form.dataset.sessionRenewUrl, { credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'text/html' } });
                    if (!response.ok || new URL(response.url).origin !== window.location.origin) throw new Error('Session not renewed');
                    const fresh = new DOMParser().parseFromString(await response.text(), 'text/html');
                    const account = fresh.querySelector('form[data-visa-request-form]');
                    const token = fresh.querySelector('meta[name="csrf-token"]');
                    if (!account || account.dataset.accountCode !== form.dataset.accountCode || !token || !token.content || token.content.length > 512) throw new Error('Session account mismatch');
                    // Other same-page forms (notably sign-out) use the same session token.
                    for (const field of document.querySelectorAll('input[name="_token"]')) field.value = token.content;
                    document.querySelector('meta[name="csrf-token"]').content = token.content;
                    sessionExpired = false;
                    button.disabled = busy;
                    sessionPanel.classList.remove('alert-warning');
                    sessionPanel.classList.add('alert-info');
                    sessionPanel.querySelector('[data-session-message]').textContent = messages.renewed;
                    sessionPanel.querySelector('[data-session-actions]').hidden = true;
                } catch {
                    sessionPanel.querySelector('[data-session-message]').textContent = messages.renewFailed;
                } finally { renewButton.disabled = false; }
            });
        }
        const showErrors = (errors, message) => {
            for (const [field, fieldMessages] of Object.entries(errors || {})) {
                // Compare names instead of building a selector from server text.
                const container = containers.find(item => item.dataset.errorFor === field) || containers.find(item => item.dataset.errorFor === 'form');
                if (!container) continue;
                const target = control(container);
                const caption = target && target.id ? document.querySelector('label[for="' + target.id + '"]') : null;
                for (const fieldMessage of [].concat(fieldMessages)) {
                    const line = document.createElement('span');
                    line.className = 'd-block';
                    line.textContent = fieldMessage;
                    container.appendChild(line);
                    const item = document.createElement('li');
                    const link = document.createElement('a');
                    link.href = '#' + container.dataset.errorTarget;
                    link.textContent = (caption ? caption.textContent.trim() + ': ' : '') + fieldMessage;
                    item.appendChild(link);
                    list.appendChild(item);
                }
                container.hidden = false;
                if (target && target.matches && target.matches('input, select, textarea')) {
                    target.setAttribute('aria-invalid', 'true');
                    target.classList.add('is-invalid');
                }
            }
            if (intro) intro.textContent = message || messages.fixErrors;
            summary.hidden = false;
            summary.focus();
        };
        const json = request => {
            try {
                return JSON.parse(request.responseText);
            } catch {
                return null;
            }
        };
        // Only this site's own request detail page is followed, given as an absolute or relative URL.
        const detailUrl = value => {
            if (typeof value !== 'string') return null;
            try {
                const url = new URL(value, window.location.href);
                return url.origin === window.location.origin && /^\/staff\/visa\/requests\/VIS-[0-9]{6,20}$/.test(url.pathname) ? url.href : null;
            } catch {
                return null;
            }
        };
        const finish = request => {
            const body = json(request);
            const next = (request.status === 200 || request.status === 201) && body ? detailUrl(body.redirect) : null;
            if (next) {
                window.location.assign(next);
                return;
            }
            progress.hidden = true;
            setBusy(false);
            if (request.status === 422 && body && body.errors) showErrors(body.errors, body.message);
            else if (request.status === 503) showAlert(body && body.message ? body.message : messages.uncertain);
            else if (request.status === 413) showAlert(messages.tooLarge);
            else if (request.status === 401 || request.status === 419) showSession();
            else if (request.status === 403) showAlert(messages.forbidden);
            else showAlert(messages.unexpected);
        };

        // Display-only profit. Amounts use the server's exact format and are compared as BigInt thousandths, so no
        // floating-point rounding is ever shown; nothing is calculated until both amounts are valid, and nothing is posted.
        const profit = form.querySelector('[data-profit]');
        const sale = document.getElementById('request-sale_amount');
        const cost = document.getElementById('request-cost_amount');
        const currency = document.getElementById('request-currency_code');
        if (profit && sale && cost && typeof BigInt === 'function') {
            const thousandths = text => {
                const match = /^(0|[1-9][0-9]{0,14})(?:\.([0-9]{1,3}))?$/.exec(text);
                return match ? BigInt(match[1]) * BigInt(1000) + BigInt((match[2] || '').padEnd(3, '0')) : null;
            };
            const update = () => {
                const a = thousandths(sale.value);
                const b = thousandths(cost.value);
                if (a === null || b === null) { profit.textContent = '—'; return; }
                const difference = a - b;
                const size = difference < BigInt(0) ? -difference : difference;
                const thousand = BigInt(1000);
                profit.textContent = (difference < BigInt(0) ? '-' : '') + (size / thousand).toString() + '.' + (size % thousand).toString().padStart(3, '0')
                    + (currency && currency.value ? ' ' + currency.value : '');
            };
            for (const control of [sale, cost, currency]) {
                if (!control) continue;
                control.addEventListener('input', update);
                control.addEventListener('change', update);
            }
            update();
        }

        form.addEventListener('submit', event => {
            if (event.defaultPrevented) return;
            if (sessionExpired) { event.preventDefault(); showSession(); return; }
            if (busy) {
                event.preventDefault();
                return;
            }
            if (!form.checkValidity()) return;
            event.preventDefault();
            clearErrors();
            setBusy(true);
            progress.hidden = false;
            bar.setAttribute('aria-valuenow', '0');
            bar.firstElementChild.style.width = '0%';
            text.textContent = '';
            try {
                send();
            } catch {
                // The request may or may not have left the browser; release the form and say so, never retry by itself.
                progress.hidden = true;
                setBusy(false);
                showAlert(messages.unexpected);
            }
        });
        const send = () => {
            const request = new XMLHttpRequest();
            request.open('POST', form.action);
                // A stalled connection must end in an honest unknown outcome, not leave the form busy indefinitely.
                request.timeout = 300000;
            request.setRequestHeader('Accept', 'application/json');
            request.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
            request.upload.addEventListener('progress', progressEvent => {
                if (!progressEvent.lengthComputable || progressEvent.total <= 0) return;
                const percent = Math.min(100, Math.floor(progressEvent.loaded / progressEvent.total * 100));
                bar.setAttribute('aria-valuenow', String(percent));
                bar.firstElementChild.style.width = percent + '%';
                text.textContent = messages.progress.replace(':loaded', size(progressEvent.loaded)).replace(':total', size(progressEvent.total));
            });
            // All bytes were sent: the server is now saving. This is not a scan or a success.
            request.upload.addEventListener('load', () => { text.textContent = messages.saving; });
            request.addEventListener('load', () => finish(request));
            for (const failure of ['error', 'abort', 'timeout']) {
                request.addEventListener(failure, () => {
                    progress.hidden = true;
                    setBusy(false);
                    showAlert(messages.network);
                });
            }
            request.send(new FormData(form));
        };
        window.addEventListener('pageshow', () => {
            if (busy) {
                progress.hidden = true;
                setBusy(false);
            }
        });
    }
})();
