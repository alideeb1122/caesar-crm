function receiveVerificationToken() {
    const token = new URLSearchParams(window.location.hash.slice(1)).get('token');
    if (window.location.hash) window.history.replaceState(null, '', window.location.pathname + window.location.search);
    if (token && /^[0-9a-f]{64}$/.test(token)) document.querySelector('#token').value = token;
}

receiveVerificationToken();
window.addEventListener('hashchange', receiveVerificationToken);
