(function () {
    'use strict';
    const root = document.documentElement;
    root.classList.add('owner-overview-preparing');
    // If the deferred enhancement never loads, the existing server-rendered page still becomes usable.
    const deadline = window.setTimeout(() => root.classList.remove('owner-overview-preparing'), 4000);
    document.addEventListener('owner-overview-ready', () => {
        window.clearTimeout(deadline);
        root.classList.remove('owner-overview-preparing');
    }, { once: true });
}());
