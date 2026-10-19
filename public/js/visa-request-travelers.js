(() => {
    'use strict';
    const root = document.querySelector('[data-visa-request-travelers]');
    const native = document.getElementById('request-passport_lines');
    if (!root || !native) return;
    const initial = native.value.replace(/[ \t\r\n]+$/, '').split(/\r\n|\r|\n/);
    // An invalid oversized native submission stays fully visible for correction, never silently truncated.
    if (initial.length > 20) return;
    const count = root.querySelector('[data-traveler-count]');
    const fields = root.querySelector('[data-traveler-fields]');
    const controls = [];
    count.value = String(initial.length);
    const sync = () => { native.value = controls.slice(0, Number(count.value)).map(input => input.value).join('\n'); };
    for (let index = 0; index < 20; index++) {
        const cell = document.createElement('div');
        cell.className = 'col-sm-6';
        const label = document.createElement('label');
        label.className = 'form-label';
        label.htmlFor = 'request-passport-' + (index + 1);
        label.textContent = root.dataset.passportLabel.replace(':number', String(index + 1));
        const input = document.createElement('input');
        input.type = 'text';
        input.id = label.htmlFor;
        input.className = 'form-control';
        input.dir = 'ltr';
        input.autocomplete = 'off';
        input.spellcheck = false;
        input.value = initial[index] || '';
        input.setAttribute('aria-describedby', 'request-passport_lines-error');
        input.addEventListener('input', sync);
        cell.append(label, input);
        fields.appendChild(cell);
        controls.push(input);
    }
    const resize = () => {
        for (const [index, input] of controls.entries()) {
            const visible = index < Number(count.value);
            input.parentElement.hidden = !visible;
            input.disabled = !visible;
            input.required = visible;
        }
        sync();
    };
    count.addEventListener('change', resize);
    native.required = false;
    document.querySelector('[data-passport-native]').hidden = true;
    root.hidden = false;
    resize();
})();
