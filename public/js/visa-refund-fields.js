(() => {
    'use strict';

    document.querySelectorAll('[data-visa-refund-form]').forEach((form) => {
        const status = form.querySelector('#request-status');
        const fields = Array.from(form.querySelectorAll('[data-visa-refund-field]'));
        if (fields.length === 0) return;

        const update = () => {
            const refundable = (status ? status.value : form.dataset.currentStatus) === 'rejected';
            fields.forEach((field) => {
                field.hidden = !refundable;
                field.querySelectorAll('input').forEach((input) => { input.disabled = !refundable; });
            });
        };

        status?.addEventListener('change', update);
        update();
    });
})();
