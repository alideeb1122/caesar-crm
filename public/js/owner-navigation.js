const mobileNavigation = document.querySelector('.mobile-navigation');
const navigationToggle = mobileNavigation.querySelector('summary');

document.addEventListener('keydown', (event) => {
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
