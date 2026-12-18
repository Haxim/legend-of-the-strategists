(() => {
    const preference = 'lots-letter-shortcuts';
    const actions = '#lots-actions .lots-action-button';
    const toggle = '[data-lots-shortcut-toggle]';
    const typing = 'input, textarea, select, [contenteditable]:not([contenteditable="false"]), [role="textbox"], [role="combobox"]';
    let enabled = true;
    try { enabled = localStorage.getItem(preference) !== 'off'; } catch {}

    function assignKeys() {
        const bindings = new Map();
        for (const button of document.querySelectorAll(actions)) {
            const key = button.dataset.lotsClassicKey;
            if (enabled && key && !bindings.has(key)) {
                bindings.set(key, button);
                button.dataset.lotsKey = key;
                button.setAttribute('aria-keyshortcuts', key.toUpperCase());
            } else {
                delete button.dataset.lotsKey;
                button.removeAttribute('aria-keyshortcuts');
            }
        }
        const control = document.querySelector(toggle);
        if (control) {
            control.hidden = false;
            control.setAttribute('aria-pressed', String(enabled));
        }
        return bindings;
    }

    let refreshQueued = false;
    const observer = new MutationObserver(() => {
        if (refreshQueued) return;
        refreshQueued = true;
        requestAnimationFrame(() => {
            refreshQueued = false;
            assignKeys();
        });
    });
    function connect() {
        observer.disconnect();
        const panel = document.querySelector('#lots-actions');
        if (panel) observer.observe(panel, {childList: true, subtree: true, characterData: true});
        assignKeys();
    }

    connect();
    document.addEventListener('turbo:load', connect);
    document.addEventListener('turbo:before-cache', () => observer.disconnect());
    document.addEventListener('click', event => {
        if (!event.target.closest(toggle)) return;
        enabled = !enabled;
        try { localStorage.setItem(preference, enabled ? 'on' : 'off'); } catch {}
        assignKeys();
    });
    document.addEventListener('keydown', event => {
        if (!enabled || event.defaultPrevented || event.repeat || event.isComposing ||
            event.ctrlKey || event.altKey || event.metaKey || event.shiftKey || !/^[a-z0-9]$/i.test(event.key)) return;
        if (event.target instanceof Element && event.target.closest(typing)) return;
        if (document.querySelector('dialog[open], .modal.show, [aria-modal="true"]')) return;

        const button = assignKeys().get(event.key.toLowerCase());
        if (!button || button.disabled || button.getClientRects().length === 0) return;
        event.preventDefault();
        button.click();
    });
})();
