(() => {
    const field = document.getElementById('token');
    const token = window.location.hash.slice(1) || field.value;
    if (!/^[0-9a-f]{64}$/.test(token)) return;
    field.value = token;
    document.getElementById('lots-email-code').hidden = true;
    window.history.replaceState(null, '', window.location.pathname);
})();
