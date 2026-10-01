const mobileNavigation = document.querySelector('.mobile-navigation');
const navigationToggle = mobileNavigation.querySelector('summary');

document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape' && mobileNavigation.open) {
        mobileNavigation.open = false;
        if (mobileNavigation.contains(document.activeElement)) navigationToggle.focus();
    }
});

document.addEventListener('pointerdown', (event) => {
    if (!mobileNavigation.contains(event.target)) mobileNavigation.open = false;
});

mobileNavigation.addEventListener('focusout', (event) => {
    if (event.relatedTarget && !mobileNavigation.contains(event.relatedTarget)) mobileNavigation.open = false;
});

window.matchMedia('(min-width: 701px)').addEventListener('change', (event) => {
    if (!event.matches) return;
    if (mobileNavigation.contains(document.activeElement)) document.querySelector('#content').focus();
    mobileNavigation.open = false;
});
