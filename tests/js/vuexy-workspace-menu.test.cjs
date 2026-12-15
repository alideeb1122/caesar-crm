const { test } = require('node:test');
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');
const { runInNewContext } = require('node:vm');

// DOM and the licensed Menu/Helpers SDK are the boundaries; exercise our event wiring, not vendor internals.
function fixture(mobile, groupedLinks) {
    let activeElement;
    const classes = new Set(['no-js']);
    function element() {
        const node = new EventTarget();
        const attributes = new Map();
        Object.assign(node, { hidden: false, children: [], value: '', open: false,
            setAttribute: (key, value) => attributes.set(key, value),
            getAttribute: key => attributes.get(key),
            focus: () => { if (activeElement !== node) { activeElement = node; node.dispatchEvent(new Event('focus')); } },
            getClientRects: () => [1],
            contains: target => target === node,
            append: child => node.children.push(child),
            replaceChildren: () => { node.children = []; },
        });
        return node;
    }
    const sidebar = element(), page = element(), desktopToggle = element(), mobileToggle = element();
    const overlay = element(), account = element(), search = element(), panel = element();
    const list = element(), empty = element(), searchWrapper = element(), area = element(), accountSummary = element();
    panel.hidden = true;
    account.querySelector = () => accountSummary;
    const links = (groupedLinks ?? [{ href: '/staff', textContent: 'Home' }, { href: '/staff/sessions', textContent: 'Sessions' }])
        .map(({ group, ...link }) => Object.assign(element(), link, { closest: selector => selector === '.menu-sub' && group
            ? { parentElement: { querySelector: query => query === '.menu-toggle > div' ? { textContent: ` ${group} ` } : null } } : null }));
    sidebar.querySelector = () => desktopToggle;
    sidebar.querySelectorAll = selector => selector.includes('menu-inner') ? links : [desktopToggle, ...(selector.includes('input') ? [search] : []), ...links];
    panel.querySelector = selector => selector === 'ul' ? list : selector === 'a' ? list.children[0]?.children[0] : empty;
    const media = new EventTarget(); media.matches = mobile;
    const document = new EventTarget();
    document.documentElement = { classList: {
        remove: name => classes.delete(name),
        toggle: (name, enabled) => enabled ? classes.add(name) : classes.delete(name),
    } };
    document.getElementById = id => ({ 'layout-menu': sidebar, 'workspace-menu-search': search, 'workspace-search-results': panel })[id];
    document.querySelector = selector => ({ '.layout-page': page, '.layout-overlay': overlay, '.workspace-drawer-toggle': mobileToggle, '.workspace-account': account, '.workspace-search': searchWrapper, '.workspace-area': area })[selector];
    document.querySelectorAll = () => [desktopToggle, mobileToggle, overlay];
    document.createElement = element;
    Object.defineProperty(document, 'activeElement', { get: () => activeElement });
    let collapsed = mobile;
    const notifications = [];
    let toggleCallback = () => {};
    const Helpers = { setAutoUpdate() {}, isSmallScreen: () => media.matches, isCollapsed: () => collapsed,
        setCollapsed(next) { notifications.push(() => { collapsed = next; toggleCallback(); }); },
        toggleCollapsed() { this.setCollapsed(!collapsed); },
        on(name, callback) { toggleCallback = callback; },
    };
    const source = readFileSync(join(__dirname, '../../public/js/vuexy-workspace-menu.js'), 'utf8').replace(/^import .*;\r?\n/gm, '');
    let menuConfig;
    runInNewContext(source, { document, window: { matchMedia: () => media }, Helpers, Menu: class { constructor(el, config) { menuConfig = config; } } });
    const flush = () => { while (notifications.length) notifications.shift()(); };
    flush();
    return { document, sidebar, page, desktopToggle, mobileToggle, overlay, account, accountSummary, search, panel, list, empty, media, links, classes, flush, menuConfig, element, active: () => activeElement };
}

for (const mobile of [false, true]) test(`menu toggles after the vendor transition and preserves focus/inert state (${mobile ? 'mobile' : 'desktop'})`, () => {
    const screen = fixture(mobile);
    assert.equal(screen.classes.has('no-js'), false);
    const toggle = mobile ? screen.mobileToggle : screen.desktopToggle;
    assert.equal(toggle.getAttribute('aria-expanded'), String(!mobile));
    toggle.dispatchEvent(new Event('click'));
    screen.flush();
    assert.equal(toggle.getAttribute('aria-expanded'), String(mobile));
    assert.equal(screen.page.inert, mobile);
    assert.equal(screen.sidebar.inert, false);
    if (mobile) {
        assert.equal(screen.active(), screen.desktopToggle);
        const escape = new Event('keydown'); escape.key = 'Escape';
        screen.document.dispatchEvent(escape); screen.flush();
        assert.equal(screen.page.inert, false);
        assert.equal(screen.sidebar.inert, true);
        assert.equal(screen.active(), screen.mobileToggle);
    }
});

test('menu suggestions expose only existing scoped links and clear on empty search', () => {
    const screen = fixture(false);
    screen.search.value = 's'; screen.search.dispatchEvent(new Event('input'));
    assert.equal(screen.panel.hidden, false);
    assert.deepEqual(screen.list.children.map(row => row.children[0].href), ['/staff/sessions']);
    screen.search.value = 'owner'; screen.search.dispatchEvent(new Event('input'));
    assert.equal(screen.empty.hidden, false);
    assert.equal(screen.list.children.length, 0);
    screen.search.value = ''; screen.search.dispatchEvent(new Event('input'));
    assert.equal(screen.panel.hidden, true);
});

test('a link inside a closed group is found by its own or its group name and its result names the group', () => {
    const screen = fixture(false, [{ href: '/owner', textContent: 'Overview' }, { href: '/owner/finance-reports', textContent: 'Comprehensive report', group: 'Finance' },
        { href: '/owner/workspace/reports', textContent: 'Reports', group: 'Company administration' }]);
    screen.search.value = 'finance'; screen.search.dispatchEvent(new Event('input'));
    assert.deepEqual(screen.list.children.map(row => row.children[0].href), ['/owner/finance-reports']);
    const result = screen.list.children[0].children[0];
    assert.equal(result.textContent, 'Comprehensive report');
    assert.equal(result.children[0].textContent, 'Finance');
    screen.search.value = 'report'; screen.search.dispatchEvent(new Event('input'));
    assert.deepEqual(screen.list.children.map(row => row.children[0].href), ['/owner/finance-reports', '/owner/workspace/reports']);
    screen.search.value = 'overview'; screen.search.dispatchEvent(new Event('input'));
    assert.equal(screen.list.children[0].children[0].children.length, 0, 'A top-level link names no group.');
});

test('a group toggle reports its expanded state as the vendor menu opens and closes it', () => {
    const screen = fixture(false);
    const toggle = screen.element();
    toggle.setAttribute('aria-expanded', 'false');
    assert.equal(screen.menuConfig.closeChildren, false);
    assert.notEqual(screen.menuConfig.onOpen(null, null, toggle), false, 'The open is never vetoed.');
    assert.equal(toggle.getAttribute('aria-expanded'), 'true');
    screen.menuConfig.onClose(null, null, toggle);
    assert.equal(toggle.getAttribute('aria-expanded'), 'false');
});

test('open drawer traps keyboard focus and closes through overlay or breakpoint change', () => {
    const screen = fixture(true);
    screen.mobileToggle.dispatchEvent(new Event('click')); screen.flush();
    const backwards = new Event('keydown', { cancelable: true }); backwards.key = 'Tab'; backwards.shiftKey = true;
    screen.document.dispatchEvent(backwards);
    assert.equal(screen.active(), screen.links.at(-1));
    const forwards = new Event('keydown', { cancelable: true }); forwards.key = 'Tab';
    screen.document.dispatchEvent(forwards);
    assert.equal(screen.active(), screen.desktopToggle);
    screen.overlay.dispatchEvent(new Event('click')); screen.flush();
    assert.equal(screen.page.inert, false);
    assert.equal(screen.sidebar.inert, true);
    screen.mobileToggle.dispatchEvent(new Event('click')); screen.flush();
    screen.media.matches = false; screen.media.dispatchEvent(new Event('change')); screen.flush();
    assert.equal(screen.page.inert, false);
    assert.equal(screen.sidebar.inert, false);
});

test('outside click dismisses panels and Escape restores focus from a hidden panel', () => {
    const screen = fixture(false);
    screen.account.open = true;
    screen.search.value = 's'; screen.search.dispatchEvent(new Event('input'));
    const outside = new Event('click'); Object.defineProperty(outside, 'target', { value: { closest: () => null } });
    screen.document.dispatchEvent(outside);
    assert.equal(screen.account.open, false);
    assert.equal(screen.panel.hidden, true);
    screen.account.open = true;
    const escape = new Event('keydown'); escape.key = 'Escape';
    screen.document.dispatchEvent(escape);
    assert.equal(screen.active(), screen.accountSummary);
    screen.search.dispatchEvent(new Event('input'));
    screen.document.dispatchEvent(escape);
    assert.equal(screen.panel.hidden, true);
    assert.equal(screen.active(), screen.search);
});

test('Escape from a result closes suggestions before a second Escape closes the drawer', () => {
    const screen = fixture(true);
    screen.mobileToggle.dispatchEvent(new Event('click')); screen.flush();
    screen.search.value = 's'; screen.search.focus();
    const down = new Event('keydown', { cancelable: true }); down.key = 'ArrowDown';
    screen.search.dispatchEvent(down);
    assert.equal(screen.active(), screen.list.children[0].children[0]);
    const escape = new Event('keydown'); escape.key = 'Escape';
    screen.document.dispatchEvent(escape); screen.flush();
    assert.equal(screen.panel.hidden, true);
    assert.equal(screen.active(), screen.search);
    assert.equal(screen.page.inert, true);
    screen.document.dispatchEvent(escape); screen.flush();
    assert.equal(screen.page.inert, false);
    assert.equal(screen.active(), screen.mobileToggle);
});

test('the filter input participates in drawer focus wrapping when other links are not visible', () => {
    const screen = fixture(true);
    screen.mobileToggle.dispatchEvent(new Event('click')); screen.flush();
    for (const link of screen.links) link.getClientRects = () => [];
    const backwards = new Event('keydown', { cancelable: true }); backwards.key = 'Tab'; backwards.shiftKey = true;
    screen.document.dispatchEvent(backwards);
    assert.equal(backwards.defaultPrevented, true);
    assert.equal(screen.active(), screen.search);
    const forwards = new Event('keydown', { cancelable: true }); forwards.key = 'Tab';
    screen.document.dispatchEvent(forwards);
    assert.equal(forwards.defaultPrevented, true);
    assert.equal(screen.active(), screen.desktopToggle);
});
