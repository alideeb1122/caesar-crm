(() => {
    'use strict';
    const rail = document.querySelector('.rail');
    const tip = document.getElementById('rail-tip');
    if (rail && tip) {
        for (const link of rail.querySelectorAll('.rail-options [aria-label]')) {
            const show = () => {
                tip.textContent = link.getAttribute('aria-label');
                const bounds = link.getBoundingClientRect();
                tip.style.top = bounds.top + 'px';
                tip.classList.add('visible');
            };
            const hide = () => tip.classList.remove('visible');
            link.addEventListener('mouseenter', show);
            link.addEventListener('focus', show);
            link.addEventListener('mouseleave', hide);
            link.addEventListener('blur', hide);
        }
        rail.querySelector('.rail-options')?.addEventListener('scroll', () => tip.classList.remove('visible'));
    }
    const dashboard = document.querySelector('.agreed-owner');
    if (dashboard) {
        dashboard.classList.add('tabs-ready');
        for (const button of dashboard.querySelectorAll('[data-owner-tab]')) {
            button.addEventListener('click', () => {
                dashboard.dataset.tab = button.dataset.ownerTab;
                for (const tab of dashboard.querySelectorAll('[data-owner-tab]')) {
                    tab.setAttribute('aria-pressed', String(tab === button));
                }
            });
        }
    }
    for (const toggle of document.querySelectorAll('[data-password-toggle]')) {
        const input = document.getElementById(toggle.dataset.passwordToggle);
        if (!input) continue;
        const conceal = () => {
            input.type = 'password';
            toggle.setAttribute('aria-pressed', 'false');
            toggle.setAttribute('aria-label', toggle.dataset.showLabel);
        };
        toggle.hidden = false;
        toggle.addEventListener('click', () => {
            const visible = input.type === 'password';
            input.type = visible ? 'text' : 'password';
            toggle.setAttribute('aria-pressed', String(visible));
            toggle.setAttribute('aria-label', visible ? toggle.dataset.hideLabel : toggle.dataset.showLabel);
        });
        input.form?.addEventListener('submit', conceal);
        window.addEventListener('pageshow', conceal);
    }
    const more = document.querySelector('.rail-more');
    more?.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') {
            more.open = false;
            more.querySelector('summary').focus();
        }
    });
})();
