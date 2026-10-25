(() => {
    'use strict';
    // Display-only fare preview for x-reservation-ticket-finance. Amounts and counts follow the TicketInput shapes and are
    // computed as exact BigInt thousandths, so no floating-point rounding is ever shown; nothing is posted and the server
    // recomputes and decides. Only an ordinary negative result asks for loss_confirmed; a refund may be negative as entered.
    const root = document.querySelector('[data-ticket-finance]');
    if (!root || typeof BigInt !== 'function') return;
    const ORDINARY = ['issued', 'change', 'split'];
    const REFUND = ['full_refund', 'partial_refund'];
    const CATEGORIES = ['adult', 'child', 'infant'];
    const ZERO = BigInt(0);
    const THOUSAND = BigInt(1000);
    const MAX = BigInt('999999999999999999'); // DECIMAL(18,3) maximum in thousandths, as TicketFares.
    const field = name => root.querySelector('[name="' + name + '"]');
    const part = (name, value) => root.querySelector('[data-ticket-' + name + (value === undefined ? '' : '="' + value + '"') + ']');
    const message = name => root.getAttribute('data-message-' + name) || '';
    const read = name => { const control = field(name); return control && typeof control.value === 'string' ? control.value : ''; };
    const money = raw => {
        const match = /^(0|[1-9][0-9]{0,14})(?:\.([0-9]{1,3}))?$/.exec(raw);
        return match && match[0] === raw ? BigInt(match[1]) * THOUSAND + BigInt((match[2] || '').padEnd(3, '0')) : null;
    };
    const count = raw => {
        const match = /^(0|[1-9][0-9]{0,17})$/.exec(raw);
        return match && match[0] === raw ? BigInt(raw) : null;
    };
    const decimal = size => {
        const absolute = size < ZERO ? -size : size;
        return (size < ZERO ? '-' : '') + (absolute / THOUSAND).toString() + '.' + (absolute % THOUSAND).toString().padStart(3, '0');
    };
    // Figures are isolated left-to-right and written as text only, never as HTML.
    const figure = (target, text) => {
        if (!target) return;
        target.textContent = '';
        if (text === null) { target.textContent = '—'; return; }
        const bdi = document.createElement('bdi');
        bdi.setAttribute('dir', 'ltr');
        bdi.textContent = text;
        target.appendChild(bdi);
    };
    const toggle = (element, active) => { element.hidden = !active; element.disabled = !active; };

    const countFields = CATEGORIES.map(category => category + '_count');
    const unitFields = category => [category + '_unit_sale_amount', category + '_unit_cost_amount'];
    const moneyFields = ['total_sale_amount', 'total_cost_amount', 'refund_to_customer', 'refund_from_supplier']
        .concat(...CATEGORIES.map(unitFields));
    const sources = ['operation_type', 'currency', 'fare_mode'].concat(countFields, moneyFields);
    const result = part('result');
    const hint = part('hint');
    const loss = part('loss');
    const lossText = part('loss-text');
    const confirmation = part('confirmation');
    const checkbox = field('loss_confirmed');

    // A raw value is missing, malformed (including any negative sign) or parsed; malformed wins over missing.
    const problem = (names, parse, invalid) => {
        const raws = names.map(read);
        if (raws.some(raw => raw !== '' && parse(raw) === null)) return message(invalid);
        return raws.some(raw => raw === '') ? message('incomplete') : '';
    };
    const compute = (operation, mode, counts, lines) => {
        if (!ORDINARY.includes(operation) && !REFUND.includes(operation)) return { issue: message('operation') };
        if (ORDINARY.includes(operation) && mode !== 'total_only' && mode !== 'per_category') return { issue: message('mode') };
        const countIssue = problem(countFields, count, 'count');
        if (countIssue) return { issue: countIssue };
        if (CATEGORIES.every(category => counts[category] === ZERO)) return { issue: message('passengers') };
        if (REFUND.includes(operation)) {
            const issue = problem(['refund_to_customer', 'refund_from_supplier'], money, 'money');
            return issue ? { issue } : { amount: money(read('refund_from_supplier')) - money(read('refund_to_customer')) };
        }
        if (mode === 'total_only') {
            const issue = problem(['total_sale_amount', 'total_cost_amount'], money, 'money');
            return issue ? { issue } : { amount: money(read('total_sale_amount')) - money(read('total_cost_amount')) };
        }
        const active = CATEGORIES.filter(category => counts[category] !== ZERO);
        const issue = problem([].concat(...active.map(unitFields)), money, 'money');
        if (issue) return { issue };
        const totals = { sale: ZERO, cost: ZERO };
        for (const category of active) {
            for (const side of ['sale', 'cost']) {
                const line = money(read(category + '_unit_' + side + '_amount')) * counts[category];
                totals[side] += line;
                if (line > MAX || totals[side] > MAX) return { issue: message('overflow') };
                lines[category + '-' + side] = line;
            }
        }
        lines.sale = totals.sale;
        lines.cost = totals.cost;
        return { amount: totals.sale - totals.cost };
    };

    const update = () => {
        for (const name of countFields) { const control = field(name); if (control && control.setCustomValidity) control.setCustomValidity(read(name) !== '' && count(read(name)) === null ? message('count') : ''); }
        for (const name of moneyFields) { const control = field(name); if (control && control.setCustomValidity) control.setCustomValidity(read(name) !== '' && money(read(name)) === null ? message('money') : ''); }
        const operation = read('operation_type');
        const mode = read('fare_mode');
        const ordinary = ORDINARY.includes(operation);
        const counts = {};
        for (const category of CATEGORIES) counts[category] = count(read(category + '_count'));
        for (const branch of root.querySelectorAll('[data-ticket-branch]')) {
            const kind = branch.getAttribute('data-ticket-branch');
            toggle(branch, kind === 'ordinary' ? ordinary : REFUND.includes(operation));
        }
        for (const branch of root.querySelectorAll('[data-ticket-fare-branch]')) toggle(branch, ordinary && branch.getAttribute('data-ticket-fare-branch') === mode);
        // Only a valid zero count closes its category; an unfinished count keeps the rates reachable.
        for (const row of root.querySelectorAll('[data-ticket-category]')) toggle(row, ordinary && mode === 'per_category' && counts[row.getAttribute('data-ticket-category')] !== ZERO);

        const lines = {};
        const outcome = compute(operation, mode, counts, lines);
        const currency = read('currency');
        const amount = outcome.issue === undefined && currency !== '' ? outcome.amount : null;
        const suffix = ' ' + currency;
        for (const category of CATEGORIES) for (const side of ['sale', 'cost']) figure(part('line', category + '-' + side), lines[category + '-' + side] === undefined || amount === null ? null : decimal(lines[category + '-' + side]) + suffix);
        for (const side of ['sale', 'cost']) figure(part('total', side), lines[side] === undefined || amount === null ? null : decimal(lines[side]) + suffix);
        figure(result, amount === null ? null : decimal(amount) + suffix);
        if (hint) hint.textContent = outcome.issue !== undefined ? outcome.issue : (currency === '' ? message('incomplete') : '');

        const negative = ordinary && amount !== null && amount < ZERO;
        if (result) { if (negative) result.classList.add('text-danger-emphasis'); else result.classList.remove('text-danger-emphasis'); }
        if (loss) loss.hidden = !negative;
        if (lossText) {
            lossText.textContent = '';
            if (negative) {
                const [before, after = ''] = String(lossText.getAttribute('data-template') || ':amount').split(':amount');
                const head = document.createElement('span');
                head.textContent = before;
                const tail = document.createElement('span');
                tail.textContent = after;
                lossText.appendChild(head);
                figure(lossText.appendChild(document.createElement('span')), decimal(-amount) + suffix);
                lossText.appendChild(tail);
            }
        }
        if (confirmation) confirmation.hidden = !negative;
        if (checkbox) {
            checkbox.disabled = !negative;
            checkbox.required = negative;
            if (!negative) checkbox.checked = false;
        }
    };

    // A changed source invalidates an earlier confirmation; the restored first render keeps the submitted one.
    const snapshot = () => sources.map(read).join('\u0000');
    let last = snapshot();
    const changed = () => {
        const next = snapshot();
        if (next !== last && checkbox) checkbox.checked = false;
        last = next;
        update();
    };
    for (const name of sources) {
        const control = field(name);
        if (!control) continue;
        control.addEventListener('input', changed);
        control.addEventListener('change', changed);
    }
    window.addEventListener('pageshow', update);
    update();
})();
