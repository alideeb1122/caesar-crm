(() => {
    'use strict';
    if (!document.body || !document.body.classList.contains('password-recovery')) return;
    // Same shape as PasswordResetToken::hash: Laravel's standard-base64 ciphertext, rawurlencoded in the mail link.
    const TOKEN = /^[A-Za-z0-9+/]+={0,2}$/;
    const MAX_TOKEN_LENGTH = 1024;

    // Secrets never stay in the address bar: drop the whole fragment and any query token, keep other parameters.
    const stripSecretUrl = () => {
        const query = new URLSearchParams(window.location.search);
        if (!window.location.hash && !query.has('token')) return;
        query.delete('token');
        const search = query.toString();
        window.history.replaceState(null, '', window.location.pathname + (search ? '?' + search : ''));
    };

    const form = document.querySelector('form[data-recovery-reset]');
    if (form) {
        const input = form.querySelector('input[name="token"]');
        const missing = document.querySelector('[data-recovery-missing]');
        const submit = form.querySelector('[data-submit-button]');
        // UX only: without a token the server rejects anyway; no-JS pages keep the native enabled button.
        const reflectToken = () => {
            if (missing) missing.hidden = input.value !== '';
            if (submit) submit.disabled = input.value === '';
        };
        const receiveToken = () => {
            const token = new URLSearchParams(window.location.hash.slice(1)).get('token');
            stripSecretUrl();
            // A malformed or absent fragment never clears the token retained by a failed POST re-render.
            if (token !== null && token.length <= MAX_TOKEN_LENGTH && TOKEN.test(token)) input.value = token;
            reflectToken();
        };
        receiveToken();
        window.addEventListener('hashchange', receiveToken);
        // form-feedback.js re-enables busy buttons on pageshow; this listener is registered after it.
        window.addEventListener('pageshow', reflectToken);

        // The language switch carries a usable token only through the fragment, and only while navigating.
        const language = document.querySelector('body.password-recovery a[hreflang]');
        if (language) {
            const plainHref = language.getAttribute('href');
            const restore = () => language.setAttribute('href', plainHref);
            language.addEventListener('click', () => {
                if (input.value === '') return;
                language.setAttribute('href', plainHref.split('#')[0] + '#token=' + encodeURIComponent(input.value));
                window.setTimeout(restore, 0);
            });
            window.addEventListener('pagehide', restore);
        }
    } else {
        stripSecretUrl();
    }

    const codes = document.querySelector('[data-recovery-codes]');
    if (codes) {
        // Best-effort address cleanup only; browsers differ on whether reload re-POSTs, so the server must not rely on it.
        window.history.replaceState(null, '', window.location.pathname + window.location.search);
        const list = codes.querySelector('[data-recovery-code-list]');
        const status = document.querySelector('[data-recovery-copy-status]');
        const cleared = document.querySelector('[data-recovery-codes-cleared]');
        const copy = codes.querySelector('[data-recovery-copy]');
        const print = codes.querySelector('[data-recovery-print]');
        const clipboard = window.navigator && window.navigator.clipboard;
        if (copy && list && status && clipboard && typeof clipboard.writeText === 'function') {
            copy.hidden = false;
            copy.addEventListener('click', () => {
                const text = Array.from(list.querySelectorAll('li'), (item) => item.textContent.trim()).join('\n');
                clipboard.writeText(text).then(
                    () => { status.textContent = status.dataset.copied; },
                    () => { status.textContent = status.dataset.failed; },
                );
            });
        }
        if (print && typeof window.print === 'function') {
            print.hidden = false;
            print.addEventListener('click', () => window.print());
        }
        // One-time codes must not survive into the back/forward cache or a restored tab.
        window.addEventListener('pagehide', () => {
            codes.remove();
            if (status) status.textContent = '';
            if (cleared) cleared.hidden = false;
        });
    }
})();
