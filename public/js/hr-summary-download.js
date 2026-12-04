// HR-WORKSPACE: after "send today's summary", start the download of exactly the snapshot just created, once. The page is
// only rendered with the link right after the click (a flashed outcome), so a reload never downloads again; the visible
// link stays as the fallback when a browser blocks the automatic start.
document.addEventListener('DOMContentLoaded', () => {
    const link = document.querySelector('a[data-auto-download]');
    if (link instanceof HTMLAnchorElement && link.href) {
        window.location.assign(link.href);
    }
});
