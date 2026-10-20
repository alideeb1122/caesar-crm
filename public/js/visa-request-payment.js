(() => {
    'use strict';
    const payment = document.getElementById('request-payment_status');
    const location = document.getElementById('request-cash_location');
    const cell = document.querySelector('[data-cash-location]');
    const customer = document.getElementById('request-customer_type');
    const label = document.querySelector('[data-customer-name-label]');
    if (payment && location && cell) {
        // A control the server marked invalid stays visible and enabled until the payment is changed, so its error is never hidden.
        let keep = location.getAttribute('aria-invalid') === 'true';
        const sync = () => {
            const cash = payment.value === 'cash_customer';
            const shown = cash || keep;
            // Disabled controls are not submitted; the value stays in the DOM so switching back to cash restores it.
            cell.hidden = !shown;
            location.disabled = !shown;
            location.required = cash;
        };
        payment.addEventListener('change', () => { keep = false; sync(); });
        window.addEventListener('pageshow', sync);
        sync();
    }
    if (customer && label) {
        const named = () => {
            const key = 'label' + customer.value.replace(/(?:^|_)([a-z])/g, (_, letter) => letter.toUpperCase());
            label.textContent = customer.value !== '' && label.dataset[key] ? label.dataset[key] : label.dataset.labelAny;
        };
        customer.addEventListener('change', named);
        window.addEventListener('pageshow', named);
        named();
    }
})();
