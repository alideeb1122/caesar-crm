(() => {
    'use strict';
    const forms = document.querySelectorAll('form[data-busy-form]');
    for (const form of forms) {
        const button = form.querySelector('[data-submit-button]');
        const label = form.querySelector('[data-submit-label]');
        const spinner = form.querySelector('[data-submit-spinner]');
        const icon = form.querySelector('[data-submit-icon]');
        const status = form.querySelector('[data-submit-status]');
        if (!button || !label || !spinner || !status) continue;
        const idleLabel = label.textContent;
        let busy = false;
        let disableTimer;
        const reset = () => {
            window.clearTimeout(disableTimer);
            busy = false;
            form.removeAttribute('aria-busy');
            button.disabled = false;
            label.textContent = idleLabel;
            spinner.hidden = true;
            if (icon) icon.removeAttribute('hidden');
            status.textContent = '';
        };
        form.addEventListener('submit', (event) => {
            if (event.defaultPrevented) return;
            if (busy) {
                event.preventDefault();
                return;
            }
            if (!form.checkValidity()) return;
            busy = true;
            form.setAttribute('aria-busy', 'true');
            label.textContent = button.dataset.busyLabel;
            status.textContent = button.dataset.busyLabel;
            spinner.hidden = false;
            if (icon) icon.setAttribute('hidden', '');
            // Keep the native POST and its submitter intact until browser submission starts.
            disableTimer = window.setTimeout(() => {
                if (event.defaultPrevented) reset();
                else button.disabled = true;
            }, 0);
        });
        form.addEventListener('invalid', reset, true);
        window.addEventListener('pageshow', reset);
    }
})();
