(() => {
    'use strict';
    const warning = document.getElementById('idle-warning');
    const button = document.getElementById('stay-active');
    const feedback = document.getElementById('session-feedback');
    if (!warning || !button || !feedback) return;
    let busy = false;
    const expired = () => {
        // A form may keep its unsaved draft visible; server-side authorization still rejects the expired session.
        warning.hidden = false;
        if (document.dispatchEvent(new Event('workspace:session-expired', { cancelable: true }))) {
            window.location.assign(warning.dataset.loginUrl);
        }
    };
    const check = async (stay = false) => {
        if (busy || (!stay && document.hidden)) return;
        busy = true;
        button.disabled = true;
        try {
            const response = await fetch(stay ? warning.dataset.activityUrl : warning.dataset.statusUrl, {
                method: stay ? 'POST' : 'GET', credentials: 'same-origin', cache: 'no-store',
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', ...(stay ? { 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content } : {}) }
            });
            if (response.status === 401 || response.status === 419) {
                expired();
                return;
            }
            if (!response.ok) throw new Error('Session status unavailable');
            const state = await response.json();
            if (!Number.isFinite(state.idle_seconds) || !Number.isFinite(state.absolute_seconds)) throw new Error('Invalid session status');
            if (state.idle_seconds <= 0 || state.absolute_seconds <= 0) {
                expired();
                return;
            }
            warning.hidden = !state.warning;
            feedback.textContent = '';
        } catch {
            warning.hidden = false;
            feedback.textContent = warning.dataset.errorMessage;
        } finally {
            busy = false;
            button.disabled = false;
        }
    };
    button.addEventListener('click', () => check(true));
    document.addEventListener('visibilitychange', () => check());
    window.setInterval(() => check(), 60000);
    check();
})();
