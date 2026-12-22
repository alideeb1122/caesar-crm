(() => {
    'use strict';
    // CRM-V5-22: a marked form with ordinary buttons keeps their words; the pressed one spins and a second submit is stopped.
    const plain = (form) => {
        const spinner = document.createElement('span');
        spinner.className = 'submit-spinner';
        spinner.setAttribute('aria-hidden', 'true');
        let locked = [];
        let busy = false;
        const reset = () => {
            busy = false;
            form.removeAttribute('aria-busy');
            spinner.remove();
            locked.forEach((control) => { control.disabled = false; });
            locked = [];
        };
        form.addEventListener('submit', (event) => {
            if (event.defaultPrevented) return;
            if (busy) {
                event.preventDefault();
                return;
            }
            busy = true;
            form.setAttribute('aria-busy', 'true');
            const buttons = Array.from(form.querySelectorAll('button:not([type="button"])'));
            (event.submitter || buttons[0])?.prepend(spinner);
            // Disabled only after the browser has read the pressed button's own name and value.
            window.setTimeout(() => {
                if (event.defaultPrevented) {
                    reset();
                    return;
                }
                locked = buttons.filter((control) => !control.disabled);
                locked.forEach((control) => { control.disabled = true; });
            }, 0);
        });
        window.addEventListener('pageshow', reset);
    };
    const forms = document.querySelectorAll('form[data-busy-form]');
    for (const form of forms) {
        const button = form.querySelector('[data-submit-button]');
        const label = form.querySelector('[data-submit-label]');
        const spinner = form.querySelector('[data-submit-spinner]');
        const icon = form.querySelector('[data-submit-icon]');
        const status = form.querySelector('[data-submit-status]');
        if (!button || !label || !spinner || !status) {
            plain(form);
            continue;
        }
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
