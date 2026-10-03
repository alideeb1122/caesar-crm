const mobileNavigation = document.querySelector('.mobile-navigation');
const navigationToggle = mobileNavigation.querySelector('summary');
const sidebar = document.querySelector('.sidebar');
const railToggle = sidebar.querySelector('.rail-toggle');
const finePointer = window.matchMedia('(hover: hover) and (pointer: fine)');
let pinned = false;
let pointerInsideRail = false;

function updateRail() {
    const keyboardFocus = sidebar.contains(document.activeElement) && document.activeElement !== railToggle && document.activeElement.matches(':focus-visible');
    const expanded = pinned || keyboardFocus || finePointer.matches && pointerInsideRail;
    sidebar.classList.toggle('is-expanded', expanded);
    railToggle.setAttribute('aria-expanded', String(expanded));
}

railToggle.addEventListener('click', () => { pinned = !pinned; updateRail(); });
sidebar.addEventListener('pointerenter', () => { pointerInsideRail = true; updateRail(); });
sidebar.addEventListener('pointerleave', () => { pointerInsideRail = false; updateRail(); });
sidebar.addEventListener('focusin', updateRail);
sidebar.addEventListener('focusout', () => queueMicrotask(updateRail));
finePointer.addEventListener('change', updateRail);

document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape' && sidebar.classList.contains('is-expanded')) {
        pinned = false;
        pointerInsideRail = false;
        if (sidebar.contains(document.activeElement)) railToggle.focus();
        updateRail();
    }
    if (event.key === 'Escape' && mobileNavigation.open) {
        mobileNavigation.open = false;
        if (mobileNavigation.contains(document.activeElement)) navigationToggle.focus();
    }
});

window.matchMedia('(max-width: 700px)').addEventListener('change', (event) => {
    if (event.matches) {
        if (document.querySelector('.sidebar').contains(document.activeElement)) navigationToggle.focus();
        return;
    }
    if (mobileNavigation.contains(document.activeElement)) document.querySelector('#content').focus();
    mobileNavigation.open = false;
});
