/*
 * CRM-MOTION-21: the shell motion that needs script, for every role in both spaces. It changes no link, form, history entry
 * or permission: the flyouts copy the links the server already filtered, the progress bar only follows a navigation the
 * browser is making, and the page transitions are the browser's own cross-document view transitions. Loaded in the head so
 * the transition listeners exist before the first render; everything touching the page waits for DOMContentLoaded.
 * Reduced motion keeps every state and drops the movement (workspace-motion.css).
 */
(function () {
    'use strict';

    const root = document.documentElement;
    const script = document.currentScript;
    const base = script ? script.src.replace(/js\/workspace-motion\.js(\?.*)?$/, '') : '/';
    const reduced = () => window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    const SWITCH_KEY = 'caesar-space-switch';

    // --- Page transitions -------------------------------------------------------------------------------------------
    // A history step back plays the content transition in reverse; a workspace switch replaces it with the plane reveal.
    function pendingSwitch() {
        try {
            const [target, at] = (sessionStorage.getItem(SWITCH_KEY) || '').split(':');
            return (target === 'argo' || target === 'caesar') && Date.now() - Number(at) < 15000 ? target : null;
        } catch (error) { return null; }
    }
    function typesFor(activation, target) {
        if (target) {
            // Towards Argo the reveal follows the reading direction; back to Caesar it returns the other way.
            const forward = (target === 'argo') !== (root.dir === 'rtl');
            return ['space-switch', 'to-' + target, forward ? 'sweep-ltr' : 'sweep-rtl'];
        }
        const back = activation && activation.navigationType === 'traverse' && activation.from && activation.entry && activation.entry.index < activation.from.index;
        return [back ? 'back' : 'forward'];
    }
    function glider(target) {
        const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
        svg.setAttribute('class', 'space-glider');
        svg.setAttribute('data-to', target);
        svg.setAttribute('viewBox', '-50 -50 100 100');
        svg.setAttribute('aria-hidden', 'true');
        svg.innerHTML = '<path d="M42 0Q41 -5 30 -6L11 -6L-13 -41L-20 -41L-10 -6L-31 -5L-41 -17L-46 -17L-42 0L-46 17L-41 17L-31 5L-10 6L-20 41L-13 41L11 6L30 6Q41 5 42 0" fill="currentColor" stroke="white" stroke-width="2"/><path class="space-glider-trim" d="M-36 0H23M-11 -32L4 -7M-11 32L4 7" fill="none" stroke-width="3"/>';
        return svg;
    }
    window.addEventListener('pageswap', event => {
        if (!event.viewTransition) return;
        typesFor(event.activation, pendingSwitch()).forEach(type => event.viewTransition.types.add(type));
    });
    window.addEventListener('pagereveal', event => {
        const target = pendingSwitch();
        try { sessionStorage.removeItem(SWITCH_KEY); } catch (error) { /* Private mode: no switch reveal. */ }
        if (!event.viewTransition) return;
        const activation = window.navigation && window.navigation.activation;
        typesFor(activation, target).forEach(type => event.viewTransition.types.add(type));
        if (!target) return;
        const plane = glider(target);
        (document.body || root).append(plane);
        event.viewTransition.finished.finally(() => plane.remove());
    });

    // --- Lordicon -----------------------------------------------------------------------------------------------------
    // Bundled glyph -> Lordicon file name under public/ui/lordicon. Only files the server lists in data-lordicons are used;
    // every other icon keeps its glyph and the CSS gesture of the same meaning.
    const LORDICONS = {
        home: 'home', plane: 'plane', bell: 'bell', calendar: 'calendar', 'calendar-stats': 'calendar', folder: 'folder', settings: 'settings',
        'chart-bar': 'chart', 'chart-donut': 'finance', 'trending-up': 'chart', 'smart-home': 'home', 'e-passport': 'passport',
        bus: 'bus', users: 'users', user: 'user', clock: 'clock', history: 'history', 'list-check': 'checklist', checklist: 'checklist',
        speakerphone: 'megaphone', mail: 'mail', messages: 'chat', eye: 'eye', devices: 'devices', sitemap: 'structure',
        lock: 'lock', 'alert-triangle': 'alert', search: 'search', logout: 'logout', plus: 'add', table: 'table',
    };
    // Icons and scenes must share one SVG ID sequence for masks and clip paths.
    function lottiePlayer() {
        if (window.lottie) return Promise.resolve(window.lottie);
        window.caesarLottieReady ??= new Promise((resolve, reject) => {
            const tag = document.createElement('script');
            tag.src = base + 'ui/lottie/lottie.min.js';
            tag.onload = () => (window.lottie ? resolve(window.lottie) : reject(new Error('lottie')));
            tag.onerror = reject;
            document.head.append(tag);
        });
        return window.caesarLottieReady;
    }
    // CRM-ICONS-21: the exports draw thin lines (wired 12 on a 430 canvas, system 15 on 240) that vanish at 20px. A parsed
    // copy gets strokes of 8% of the canvas, close to the heavier Tabler glyphs; filled system outlines get a matching
    // stroke of their own colour. The files on disk stay the original exports.
    const STROKE = 0.08;
    function embolden(data) {
        const canvas = data.w || 430;
        const factor = STROKE * canvas / (canvas >= 400 ? 12 : 15);
        const outline = { a: 0, k: Math.max(0, STROKE * canvas - 15) };
        const scale = width => {
            if (!width) return;
            if (width.a === 0) width.k = Array.isArray(width.k) ? width.k.map(value => value * factor) : width.k * factor;
            else if (Array.isArray(width.k)) width.k.forEach(frame => { if (Array.isArray(frame.s)) frame.s = frame.s.map(value => value * factor); });
        };
        const hasStroke = JSON.stringify(data).includes('"ty":"st"');
        const items = list => {
            for (let index = 0; index < list.length; index++) {
                const item = list[index];
                if (item.ty === 'gr') items(item.it || []);
                else if (item.ty === 'st') scale(item.w);
                else if (item.ty === 'fl' && !hasStroke && outline.k > 0) {
                    list.splice(++index, 0, { ty: 'st', c: item.c, o: item.o, w: outline, lc: 2, lj: 2, ml: 4, bm: 0, nm: item.nm, hd: false });
                }
            }
        };
        const layers = list => (list || []).forEach(layer => items(layer.shapes || []));
        layers(data.layers);
        (data.assets || []).forEach(asset => layers(asset.layers));
        return data;
    }
    function lordicons() {
        const available = new Set((document.body.getAttribute('data-lordicons') || '').split(/\s+/).filter(Boolean));
        if (!available.size) return;
        const files = new Map();
        function load(file) {
            if (!files.has(file)) {
                files.set(file, fetch(base + 'ui/lordicon/' + file + '.json').then(response => {
                    if (!response.ok) throw new Error('Icon unavailable');
                    return response.json();
                }).then(data => JSON.stringify(embolden(data))));
            }
            return files.get(file);
        }
        const enhance = glyph => {
            const file = LORDICONS[glyph.className.match(/tabler-([a-z0-9-]+)/)?.[1]];
            if (!available.has(file)) return;
            const control = glyph.closest('a,button,summary') || glyph.parentElement;
            const holder = document.createElement('span');
            holder.className = 'lordicon ' + glyph.className.replace(/\b(ti|tabler-[a-z0-9-]+)\b/g, '').trim();
            holder.setAttribute('aria-hidden', 'true');
            let icon;
            const restore = () => {
                glyph.classList.remove('has-lordicon');
                holder.remove();
                icon?.destroy();
            };
            Promise.all([lottiePlayer(), load(file)]).then(([lottie, source]) => {
                if (!glyph.isConnected) return;
                // Lottie mutates its input, so each control gets its own instance.
                icon = lottie.loadAnimation({ container: holder, renderer: 'svg', loop: false, autoplay: false, animationData: JSON.parse(source) });
                icon.addEventListener('data_failed', restore);
                icon.addEventListener('DOMLoaded', () => {
                    if (!glyph.isConnected || !holder.querySelector('svg path')) return restore();
                    // Same footprint as the glyph it replaces, so nothing beside it moves (workspace-motion.css enlarges the art).
                    const size = glyph.getBoundingClientRect().width;
                    if (size) holder.style.inlineSize = holder.style.blockSize = size + 'px';
                    glyph.after(holder);
                    glyph.classList.add('has-lordicon');
                    const play = () => { if (!reduced() && icon.isPaused) icon.goToAndPlay(0, true); };
                    control.addEventListener('pointerenter', play);
                    control.addEventListener('focus', play);
                    control.addEventListener('click', play);
                    if (control.matches(':hover,:focus-visible')) play();
                });
            }).catch(restore);
        };
        // Closed groups and flyouts load on first visibility.
        const observer = 'IntersectionObserver' in window && new IntersectionObserver(entries => {
            for (const entry of entries) {
                if (!entry.isIntersecting) continue;
                observer.unobserve(entry.target);
                enhance(entry.target);
            }
        });
        document.querySelectorAll(':is(a,button,summary) .ti[class*="tabler-"], .card-header .tabler-alert-triangle').forEach(glyph => {
            // Repeated row actions keep the heavier glyph and its CSS gesture instead of one player per row.
            if (glyph.closest('tbody')) return;
            if (observer) observer.observe(glyph); else enhance(glyph);
        });
    }

    // --- Collapsed sidebar flyouts --------------------------------------------------------------------------------------
    // While the desktop sidebar is collapsed, an entry opens a compact panel beside it: a group lists its own (already
    // permission-filtered) links, a single destination shows its name. The panel is a manual popover inside the entry, so it
    // is never clipped, stays in the tab order after its trigger and keeps the pointer inside the entry while crossing.
    function flyouts(sidebar) {
        if (!sidebar || !('popover' in HTMLElement.prototype)) return;
        // The vendor hover-expand would cover the flyouts; the pin keeps expanding the sidebar on purpose.
        if (window.Helpers) window.Helpers._setMenuHoverState = function () { this._removeClass('layout-menu-hover'); };
        const desktop = window.matchMedia('(min-width: 1200px)');
        const compact = () => desktop.matches && root.classList.contains('layout-menu-collapsed');
        let open = null, openTimer = 0, closeTimer = 0, pointer = 'mouse';

        function build(item) {
            const trigger = item.querySelector(':scope > .menu-link');
            if (!trigger) return null;
            const label = (trigger.querySelector(':scope > div') || trigger).textContent.trim();
            const links = Array.from(item.querySelectorAll(':scope > .menu-sub > .menu-item > a.menu-link'));
            const panel = document.createElement('section');
            panel.className = 'menu-flyout';
            panel.popover = 'manual';
            const title = document.createElement('p');
            title.className = 'menu-flyout-title';
            title.textContent = label;
            panel.append(title);
            if (links.length) {
                const list = document.createElement('ul');
                for (const link of links) {
                    const row = document.createElement('li');
                    const copy = document.createElement('a');
                    copy.href = link.href;
                    copy.className = 'menu-flyout-link';
                    if (link.hasAttribute('aria-current')) copy.setAttribute('aria-current', 'page');
                    const glyph = link.querySelector('.ti');
                    if (glyph) { const icon = glyph.cloneNode(); icon.classList.remove('menu-icon', 'icon-base', 'has-lordicon'); copy.append(icon); }
                    const text = document.createElement('span');
                    text.textContent = (link.querySelector(':scope > div') || link).textContent.trim();
                    copy.append(text);
                    // A live count keeps its data-nav-attention, so later refreshes update the copy too.
                    const count = link.querySelector('.badge');
                    if (count) copy.append(count.cloneNode(true));
                    row.append(copy);
                    list.append(row);
                }
                panel.append(list);
            } else {
                panel.classList.add('is-label');
                panel.setAttribute('aria-hidden', 'true');
            }
            trigger.after(panel);
            return { item, trigger, panel, group: links.length > 0 };
        }

        function place(entry) {
            const t = entry.trigger.getBoundingClientRect(), s = sidebar.getBoundingClientRect();
            const width = entry.panel.offsetWidth, height = entry.panel.offsetHeight;
            const left = root.dir === 'rtl' ? s.left - width - 8 : s.right + 8;
            const wanted = entry.group ? t.top - 6 : t.top + (t.height - height) / 2;
            entry.panel.style.left = Math.round(left) + 'px';
            entry.panel.style.top = Math.round(Math.max(8, Math.min(wanted, window.innerHeight - height - 8))) + 'px';
        }
        function show(entry, focusFirst) {
            clearTimeout(closeTimer);
            if (open && open !== entry) hide(open, false);
            if (!compact()) return;
            if (!entry.panel.matches(':popover-open')) entry.panel.showPopover();
            place(entry);
            open = entry;
            entry.item.classList.add('is-flyout-open');
            if (entry.group) entry.trigger.setAttribute('aria-expanded', 'true');
            if (focusFirst && entry.group) entry.panel.querySelector('a').focus();
        }
        function hide(entry, restoreFocus) {
            clearTimeout(closeTimer);
            if (entry.panel.matches(':popover-open')) entry.panel.hidePopover();
            entry.item.classList.remove('is-flyout-open');
            if (entry.group) entry.trigger.setAttribute('aria-expanded', String(entry.item.classList.contains('open')));
            if (open === entry) open = null;
            if (restoreFocus) entry.trigger.focus();
        }

        const entries = Array.from(sidebar.querySelectorAll('.menu-inner > .menu-item')).map(build).filter(Boolean);
        for (const entry of entries) {
            entry.item.addEventListener('pointerenter', event => {
                if (event.pointerType !== 'mouse' || !compact()) return;
                clearTimeout(closeTimer); clearTimeout(openTimer);
                openTimer = setTimeout(() => show(entry, false), open ? 0 : 60);
            });
            entry.item.addEventListener('pointerleave', event => {
                if (event.pointerType !== 'mouse') return;
                clearTimeout(openTimer);
                if (open === entry && !entry.item.contains(document.activeElement)) closeTimer = setTimeout(() => hide(entry, false), 220);
            });
            entry.trigger.addEventListener('focus', () => { if (compact() && entry.trigger.matches(':focus-visible')) show(entry, false); });
            entry.item.addEventListener('focusout', event => { if (open === entry && !entry.item.contains(event.relatedTarget)) hide(entry, false); });
            entry.panel.addEventListener('keydown', event => {
                const links = Array.from(entry.panel.querySelectorAll('a'));
                const at = links.indexOf(document.activeElement);
                if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                    event.preventDefault();
                    links[(at + (event.key === 'ArrowDown' ? 1 : links.length - 1)) % links.length].focus();
                }
            });
        }
        sidebar.addEventListener('pointerdown', event => { pointer = event.pointerType || 'mouse'; }, true);
        // A group button opens its flyout instead of the hidden accordion: keyboard and touch open it, a tap closes it again.
        sidebar.addEventListener('click', event => {
            if (!compact()) return;
            const trigger = event.target.closest('.menu-inner > .menu-item > button.menu-toggle');
            const entry = trigger && entries.find(candidate => candidate.trigger === trigger);
            if (!entry) return;
            event.preventDefault();
            event.stopPropagation();
            const keyboard = event.detail === 0;
            if (open === entry && !keyboard && pointer !== 'mouse') hide(entry, false); else show(entry, keyboard);
        }, true);
        sidebar.addEventListener('keydown', event => {
            if (!open || !compact()) return;
            const inward = root.dir === 'rtl' ? 'ArrowLeft' : 'ArrowRight';
            if (event.key === 'Escape') { event.stopPropagation(); hide(open, true); }
            else if (event.key === inward && document.activeElement === open.trigger && open.group) { event.preventDefault(); open.panel.querySelector('a').focus(); }
            else if (event.key === (inward === 'ArrowLeft' ? 'ArrowRight' : 'ArrowLeft') && open.panel.contains(document.activeElement)) { event.preventDefault(); hide(open, true); }
        });
        document.addEventListener('pointerdown', event => { if (open && !open.item.contains(event.target)) hide(open, false); });
        sidebar.addEventListener('scroll', () => { if (open) hide(open, false); }, true);
        window.addEventListener('resize', () => { if (open) hide(open, false); });
        new MutationObserver(() => { if (open && !compact()) hide(open, false); }).observe(root, { attributes: true, attributeFilter: ['class'] });
    }

    // --- Navigation progress ------------------------------------------------------------------------------------------
    // A thin bar while the browser loads the next page, and the current content quietly marked busy if that takes a
    // moment. Nothing is delayed; downloads and new tabs are left alone, and the bar always clears itself.
    const DOWNLOAD = /\/(download|export|exports|pdf|print)(\/|$|\?)|\.(pdf|csv|xlsx|docx|zip)(\?|$)/i;
    // V5 placeholders represent structure only. Never copy account values or build interactive controls.
    function showSkeleton(content, url) {
        const path = url.pathname.replace(/\/$/, '');
        const dashboard = /\/(owner|staff)(\/argo-space(\/sales)?)?$/.test(path);
        const cards = path.endsWith('/argo-space/clients') && url.searchParams.get('view') !== 'table';
        const shape = dashboard ? 'overview' : cards ? 'cards' : 'rows';
        const frame = document.createElement('div');
        frame.className = 'motion-skeleton';
        frame.dataset.shape = shape;
        frame.setAttribute('aria-hidden', 'true');
        frame.inert = true;
        const row = '<div><i></i><i></i><i></i><i></i></div>';
        frame.innerHTML = '<header><i></i><i></i></header>' + row.repeat(dashboard ? 3 : 6);
        if (dashboard) frame.innerHTML += '<section>' + '<i></i>'.repeat(12) + '</section>';
        content.append(frame);
    }
    let bar, pendingTimer = 0, safetyTimer = 0;
    function settle() {
        clearTimeout(pendingTimer); clearTimeout(safetyTimer);
        root.classList.remove('motion-loading', 'motion-pending');
        const content = document.getElementById('content');
        const frame = content?.querySelector(':scope > .motion-skeleton');
        if (frame) {
            frame.remove();
            content.removeAttribute('aria-busy');
        }
    }
    function begin(url) {
        if (!bar) return;
        settle();
        void bar.offsetWidth;
        root.classList.add('motion-loading');
        if (url) pendingTimer = setTimeout(() => {
            const content = document.getElementById('content');
            if (!content || content.hasAttribute('aria-busy') || content.getBoundingClientRect().top < 0) return;
            showSkeleton(content, url);
            content.setAttribute('aria-busy', 'true');
            root.classList.add('motion-pending');
        }, 300);
        safetyTimer = setTimeout(settle, 8000);
    }
    function sameDocument(url) {
        return url.origin === location.origin && url.pathname === location.pathname && url.search === location.search;
    }
    function progress() {
        bar = document.createElement('div');
        bar.className = 'motion-progress';
        bar.setAttribute('aria-hidden', 'true');
        document.body.append(bar);
        // Checked after every other listener had its turn, so a cancelled click or submit never starts the bar.
        document.addEventListener('click', event => {
            const link = event.target.closest && event.target.closest('a[href]');
            if (!link || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
            if (link.hasAttribute('download') || (link.target && link.target !== '_self') || link.hasAttribute('data-no-progress')) return;
            const url = new URL(link.href, location.href);
            if (url.origin !== location.origin || !/^https?:$/.test(url.protocol) || DOWNLOAD.test(url.pathname + url.search)) return;
            if (url.hash && sameDocument(url)) return;
            setTimeout(() => {
                if (event.defaultPrevented) return;
                // The marker sits on the chooser link itself or on the menu entry around the "return" link.
                const marked = link.closest('[data-space-switch]');
                if (marked) {
                    const chooser = link.closest('[popover]');
                    if (chooser?.hidePopover && chooser.matches(':popover-open')) chooser.hidePopover();
                    try { sessionStorage.setItem(SWITCH_KEY, marked.getAttribute('data-space-switch') + ':' + Date.now()); } catch (error) { /* No reveal. */ }
                }
                begin(marked ? null : url);
            }, 0);
        });
        document.addEventListener('submit', event => {
            const form = event.target;
            if ((form.target && form.target !== '_self') || (form.method || '').toLowerCase() === 'dialog' || DOWNLOAD.test(form.action || '')) return;
            setTimeout(() => { if (!event.defaultPrevented) begin(form.method === 'get' ? new URL(form.action, location.href) : null); }, 0);
        });
        // Leave the previous page usable if navigation is stopped or becomes a download.
        for (const type of ['keydown', 'pointerdown', 'wheel', 'touchstart']) {
            window.addEventListener(type, () => {
                if (root.classList.contains('motion-loading')) settle();
            }, { capture: true, passive: true });
        }
        window.addEventListener('pageshow', settle);
    }

    // --- Offline ------------------------------------------------------------------------------------------------------
    // The V5 offline state as a notice: shown while the browser reports no connection; checking never reloads the page,
    // so unsaved fields stay as they are.
    function offline() {
        const notice = document.querySelector('[data-motion-offline]');
        if (!notice) return;
        const status = notice.querySelector('[data-motion-offline-status]');
        const sync = () => { notice.hidden = navigator.onLine; if (status) status.textContent = ''; };
        window.addEventListener('online', sync);
        window.addEventListener('offline', sync);
        const check = notice.querySelector('[data-motion-recheck]');
        if (check) check.addEventListener('click', () => { sync(); if (!navigator.onLine && status) status.textContent = status.getAttribute('data-still'); });
        sync();
    }

    function ready() {
        progress();
        flyouts(document.getElementById('layout-menu'));
        lordicons();
        offline();
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', ready); else ready();
}());
