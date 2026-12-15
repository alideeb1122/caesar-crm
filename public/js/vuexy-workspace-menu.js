import { Helpers } from '../ui/vuexy/js/helpers.js';
import { Menu } from '../ui/vuexy/js/menu.js';

const root = document.documentElement;
const sidebar = document.getElementById('layout-menu');
const page = document.querySelector('.layout-page');
const mobileToggle = document.querySelector('.workspace-drawer-toggle');
const toggles = document.querySelectorAll('.layout-menu-toggle');
const overlay = document.querySelector('.layout-overlay');
const account = document.querySelector('.workspace-account');
const search = document.getElementById('workspace-menu-search');
const searchPanel = document.getElementById('workspace-search-results');
const smallScreen = window.matchMedia('(max-width: 1199.98px)');

window.templateName = 'caesar-road-workspace';
// Grouped menus (the Owner's): the server renders the current page's group open; each toggle then follows the vendor menu.
const expandedOn = state => (menu, item, toggle) => { toggle.setAttribute('aria-expanded', String(state)); };
Helpers.mainMenu = new Menu(sidebar, { orientation: 'vertical', closeChildren: false, onOpen: expandedOn(true), onClose: expandedOn(false) });
Helpers.setAutoUpdate(true);
Helpers.setCollapsed(Helpers.isSmallScreen(), false);
let wasDrawerOpen = false;

function syncMenuAccessibility() {
    const expanded = !Helpers.isCollapsed();
    const drawerOpen = smallScreen.matches && expanded;
    toggles.forEach(toggle => toggle.setAttribute('aria-expanded', String(expanded)));
    sidebar.inert = smallScreen.matches && !expanded;
    sidebar.setAttribute('aria-hidden', String(sidebar.inert));
    page.inert = drawerOpen;
    overlay.hidden = !drawerOpen;
    root.classList.toggle('workspace-drawer-open', drawerOpen);
    if (drawerOpen && !wasDrawerOpen) sidebar.querySelector('button').focus();
    if (!drawerOpen && wasDrawerOpen && smallScreen.matches) mobileToggle.focus();
    wasDrawerOpen = drawerOpen;
}
Helpers.on('toggle.caesarWorkspace', syncMenuAccessibility);

function closeDrawer() {
    Helpers.setCollapsed(true, false);
    syncMenuAccessibility();
    mobileToggle.focus();
}

toggles.forEach(toggle => {
    toggle.hidden = false;
    toggle.addEventListener('click', () => {
        Helpers.toggleCollapsed();
        syncMenuAccessibility();
    });
});

function trapDrawerFocus(event) {
    const focusable = Array.from(sidebar.querySelectorAll('button, a[href], input')).filter(el => el.getClientRects().length);
    const first = focusable[0];
    const last = focusable.at(-1);
    if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last.focus(); }
    else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first.focus(); }
}

document.addEventListener('keydown', event => {
    if (event.key === 'Escape') {
        // The filter sits inside the drawer: first Escape only dismisses its results, a second one closes the drawer.
        if (!searchPanel.hidden) { search.focus(); searchPanel.hidden = true; return; }
        if (account.open) { account.open = false; account.querySelector('summary').focus(); }
        if (smallScreen.matches && !Helpers.isCollapsed()) closeDrawer();
    }
    if (event.key === 'Tab' && smallScreen.matches && !Helpers.isCollapsed()) trapDrawerFocus(event);
});

smallScreen.addEventListener('change', () => {
    Helpers.setCollapsed(smallScreen.matches, false);
    syncMenuAccessibility();
});

const menuLinks = Array.from(sidebar.querySelectorAll('.menu-inner a[href]'));
// A link inside a closed group is still found, by its own name or its group's, and its result names that group. The
// group's name is its label alone, never the closed-group count hint beside it.
const groupOf = link => link.closest('.menu-sub')?.parentElement.querySelector('.menu-toggle > div')?.textContent.trim() ?? '';
function updateMenuResults() {
    const query = search.value.trim().toLocaleLowerCase();
    const matches = query ? menuLinks.filter(link => `${link.textContent} ${groupOf(link)}`.toLocaleLowerCase().includes(query)) : [];
    const list = searchPanel.querySelector('ul');
    list.replaceChildren();
    for (const link of matches) {
        const row = document.createElement('li');
        const resultLink = document.createElement('a');
        resultLink.href = link.href;
        resultLink.textContent = link.textContent.trim();
        const group = groupOf(link);
        if (group) {
            const context = document.createElement('small');
            context.textContent = group;
            resultLink.append(context);
        }
        row.append(resultLink);
        list.append(row);
    }
    searchPanel.querySelector('[data-search-empty]').hidden = matches.length !== 0;
    searchPanel.hidden = query.length === 0;
}

search.addEventListener('input', updateMenuResults);
search.addEventListener('focus', updateMenuResults);
search.addEventListener('keydown', event => {
    const firstResult = searchPanel.querySelector('a');
    if (firstResult && (event.key === 'ArrowDown' || event.key === 'Enter')) {
        event.preventDefault();
        firstResult.focus();
    }
});
document.addEventListener('click', event => {
    if (!event.target.closest('.workspace-search')) searchPanel.hidden = true;
    if (!account.contains(event.target)) account.open = false;
});

document.querySelector('.workspace-search').hidden = false;
root.classList.remove('no-js');
syncMenuAccessibility();
