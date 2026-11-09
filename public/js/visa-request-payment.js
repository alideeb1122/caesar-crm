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
    // S14-B: the method opens after a cash location, the channel after a transfer; each lists only its location's options.
    const method = document.getElementById('request-cash_method');
    const channel = document.getElementById('request-cash_channel');
    const methodCell = document.querySelector('[data-cash-method]');
    const channelCell = document.querySelector('[data-cash-channel]');
    if (payment && location && method && channel && methodCell && channelCell) {
        let keepMethod = method.getAttribute('aria-invalid') === 'true';
        let keepChannel = channel.getAttribute('aria-invalid') === 'true';
        const narrow = (select, place) => {
            for (const option of Array.from(select.options || [])) {
                const fits = option.value === '' || (option.dataset.locations || '').split(' ').includes(place);
                option.hidden = !fits;
                option.disabled = !fits;
            }
            // A value from another location is not kept selected where it does not apply.
            if (select.value !== '' && Array.from(select.options || []).some(option => option.value === select.value && option.disabled)) {
                select.value = '';
            }
        };
        const detail = () => {
            const place = payment.value === 'cash_customer' && !location.disabled ? location.value : '';
            if (place !== '') {
                narrow(method, place);
                narrow(channel, place);
            }
            const methodShown = place !== '' || keepMethod;
            methodCell.hidden = !methodShown;
            method.disabled = !methodShown;
            method.required = place !== '';
            const transfer = place !== '' && method.value === 'transfer';
            const channelShown = transfer || keepChannel;
            channelCell.hidden = !channelShown;
            channel.disabled = !channelShown;
            channel.required = transfer;
        };
        const reset = () => { keepMethod = false; keepChannel = false; detail(); };
        payment.addEventListener('change', reset);
        location.addEventListener('change', reset);
        method.addEventListener('change', () => { keepChannel = false; detail(); });
        window.addEventListener('pageshow', detail);
        detail();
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
