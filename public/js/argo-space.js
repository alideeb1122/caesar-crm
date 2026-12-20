/* ARGO-CLOSE-20: progressive behaviour of the Argo workspace screens only. Without it every form still submits and the
   server still decides: the team list shows all teams, every access section is visible and permission groups stay open. */
(() => {
    'use strict';

    /* The client form: the team list follows the branch; "whole branch" is offered only where it is granted, otherwise a
       team is required and a sole team is chosen for the reader. A kept or rejected choice stays when it still fits. */
    const teams = (branch, team, keep) => {
        const chosen = branch.selectedOptions[0];
        const whole = !chosen || chosen.dataset.whole === '1';
        const options = [...team.options].filter((option) => option.value !== '');
        options.forEach((option) => {
            const fits = option.dataset.branch === branch.value;
            option.hidden = !fits;
            option.disabled = !fits;
        });
        const visible = options.filter((option) => !option.hidden);
        team.options[0].textContent = whole ? team.dataset.wholeLabel : team.dataset.chooseLabel;
        team.required = !whole;
        if (team.selectedOptions[0]?.disabled || !keep) {
            team.value = '';
        }
        if (team.value === '' && !whole && visible.length === 1) {
            team.value = visible[0].value;
        }
    };
    document.querySelectorAll('form').forEach((form) => {
        const branch = form.querySelector('select[data-argo-branch]');
        const team = form.querySelector('select[data-argo-team]');
        if (branch && team) {
            teams(branch, team, true);
            branch.addEventListener('change', () => teams(branch, team, false));
        }
    });

    /* Tabs over sections that are all visible without scripts. The hash opens a section; arrows follow the reading direction. */
    document.querySelectorAll('[data-argo-tabs]').forEach((root) => {
        const list = root.querySelector('[data-argo-tablist]');
        const tabs = [...list.querySelectorAll('button[aria-controls]')];
        const panels = tabs.map((tab) => document.getElementById(tab.getAttribute('aria-controls')));
        const show = (index, focus) => {
            tabs.forEach((tab, i) => {
                tab.setAttribute('aria-selected', i === index ? 'true' : 'false');
                tab.tabIndex = i === index ? 0 : -1;
                panels[i].hidden = i !== index;
            });
            if (focus) {
                tabs[index].focus();
            }
        };
        list.setAttribute('role', 'tablist');
        tabs.forEach((tab, i) => {
            tab.setAttribute('role', 'tab');
            tab.id ||= 'tab-' + panels[i].id;
            panels[i].setAttribute('role', 'tabpanel');
            panels[i].setAttribute('aria-labelledby', tab.id);
            tab.addEventListener('click', () => {
                show(i, false);
                history.replaceState(null, '', '#' + panels[i].id);
            });
            tab.addEventListener('keydown', (event) => {
                const rtl = document.documentElement.dir === 'rtl';
                const step = { ArrowRight: rtl ? -1 : 1, ArrowLeft: rtl ? 1 : -1 }[event.key];
                const next = event.key === 'Home' ? 0 : event.key === 'End' ? tabs.length - 1 : step === undefined ? null : (i + step + tabs.length) % tabs.length;
                if (next !== null) {
                    event.preventDefault();
                    show(next, true);
                }
            });
        });
        const target = location.hash ? document.getElementById(decodeURIComponent(location.hash.slice(1))) : null;
        const hashed = target === null ? -1 : panels.findIndex((panel) => panel.contains(target));
        list.hidden = false;
        show(Math.max(0, hashed), false);
    });

    /* Permission groups: a live "selected / total" per group and a search over the labels. No select-all is offered. */
    document.querySelectorAll('[data-argo-permissions]').forEach((grid) => {
        const groups = [...grid.querySelectorAll('[data-argo-group]')];
        const count = (group) => {
            group.querySelector('[data-argo-count]').textContent = group.querySelectorAll('input:checked').length;
        };
        groups.forEach((group) => group.addEventListener('change', () => count(group)));
        const search = grid.parentElement.querySelector('[data-argo-permission-search="' + grid.dataset.argoPermissions + '"]');
        if (!search) {
            return;
        }
        search.hidden = false;
        search.querySelector('input').addEventListener('input', (event) => {
            const term = event.target.value.trim().toLocaleLowerCase();
            groups.forEach((group) => {
                let matches = 0;
                group.querySelectorAll('.form-check').forEach((check) => {
                    const fits = term === '' || check.textContent.toLocaleLowerCase().includes(term);
                    check.hidden = !fits;
                    matches += fits ? 1 : 0;
                });
                group.hidden = matches === 0;
                if (term !== '' && matches > 0) {
                    group.open = true;
                }
            });
        });
    });
})();
