(() => {
    'use strict';
    // Display-only profit for the create, entry-correction and change forms. Amounts use the server's exact format and are
    // compared as BigInt thousandths, so no floating-point rounding is ever shown; nothing is calculated until both amounts
    // are valid, and nothing is posted. A loss is allowed: it is only stated in words with its currency, never blocked.
    const block = document.querySelector('[data-profit-block]');
    if (!block || typeof BigInt !== 'function') return;
    const profit = block.querySelector('[data-profit]');
    const loss = block.querySelector('[data-profit-loss]');
    const lossText = block.querySelector('[data-profit-loss-text]');
    if (!profit) return;
    // A control on the page wins; otherwise the read-only context value the server rendered for this form.
    const sources = ['sale_amount', 'cost_amount', 'currency_code'].map(name => document.getElementById('request-' + name));
    const fixed = { sale_amount: block.dataset.fixedSaleAmount, cost_amount: block.dataset.fixedCostAmount, currency_code: block.dataset.fixedCurrencyCode };
    const read = (control, name) => control ? control.value : (fixed[name] || '');
    const thousandths = text => {
        const match = /^(0|[1-9][0-9]{0,14})(?:\.([0-9]{1,3}))?$/.exec(text);
        return match ? BigInt(match[1]) * BigInt(1000) + BigInt((match[2] || '').padEnd(3, '0')) : null;
    };
    const decimal = size => {
        const thousand = BigInt(1000);
        return (size / thousand).toString() + '.' + (size % thousand).toString().padStart(3, '0');
    };
    const showLoss = amount => {
        if (!loss) return;
        loss.hidden = amount === null;
        if (!lossText) return;
        lossText.textContent = '';
        if (amount === null) return;
        // The amount is isolated left-to-right inside the localized sentence.
        const [before, after = ''] = String(lossText.dataset.template || ':amount').split(':amount');
        const head = document.createElement('span');
        head.textContent = before;
        const figure = document.createElement('bdi');
        figure.setAttribute('dir', 'ltr');
        figure.textContent = amount;
        const tail = document.createElement('span');
        tail.textContent = after;
        lossText.appendChild(head);
        lossText.appendChild(figure);
        lossText.appendChild(tail);
    };
    const update = () => {
        const a = thousandths(read(sources[0], 'sale_amount'));
        const b = thousandths(read(sources[1], 'cost_amount'));
        const currency = read(sources[2], 'currency_code');
        profit.classList.remove('text-danger');
        if (a === null || b === null) { profit.textContent = '—'; showLoss(null); return; }
        const difference = a - b;
        const negative = difference < BigInt(0);
        const suffix = currency ? ' ' + currency : '';
        profit.textContent = (negative ? '-' : '') + decimal(negative ? -difference : difference) + suffix;
        if (negative) profit.classList.add('text-danger');
        showLoss(negative ? decimal(-difference) + suffix : null);
    };
    for (const control of sources) {
        if (!control) continue;
        control.addEventListener('input', update);
        control.addEventListener('change', update);
    }
    window.addEventListener('pageshow', update);
    update();
})();
