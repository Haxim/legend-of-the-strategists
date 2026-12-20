(() => {
    const preference = 'lots.classicShortcuts';
    const bound = new WeakSet();
    let enabled = true;
    try {
        enabled = localStorage.getItem(preference) !== 'off';
    } catch {
        // The control still works for this page when browser storage is unavailable.
    }
    const bindToggle = () => {
        const toggle = document.querySelector('[data-lots-shortcuts-toggle]');
        if (!toggle) return;

        toggle.setAttribute('aria-pressed', String(enabled));
        toggle.hidden = false;
        if (bound.has(toggle)) return;
        bound.add(toggle);
        toggle.addEventListener('click', () => {
            enabled = !enabled;
            toggle.setAttribute('aria-pressed', String(enabled));
            try {
                localStorage.setItem(preference, enabled ? 'on' : 'off');
            } catch {
                // Do not discard the in-page preference.
            }
        });
    };
    bindToggle();
    document.addEventListener('DOMContentLoaded', bindToggle);
    document.addEventListener('turbo:render', bindToggle);
    document.addEventListener('turbo:load', bindToggle);

    const typing = 'input, textarea, select, [contenteditable]:not([contenteditable="false"]), [role="textbox"], [role="combobox"]';

    document.addEventListener('keydown', event => {
        if (!enabled || event.defaultPrevented || event.repeat || event.isComposing ||
            event.ctrlKey || event.altKey || event.metaKey || event.shiftKey || !/^[a-z0-9]$/i.test(event.key)) return;
        if (event.target instanceof Element && event.target.closest(typing)) return;
        if (document.querySelector('dialog[open], .modal.show, [aria-modal="true"]')) return;

        const key = event.key.toLowerCase();
        const candidates = document.querySelectorAll('[data-lots-shortcut-scope] .lots-action-button[data-lots-classic-key]');
        for (const button of candidates) {
            if (button.dataset.lotsClassicKey !== key || button.disabled || button.closest('details:not([open])') || button.getClientRects().length === 0) continue;
            event.preventDefault();
            button.click();
            return;
        }
    });
})();
