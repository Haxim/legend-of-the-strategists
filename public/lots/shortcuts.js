(() => {
    const typing = 'input, textarea, select, [contenteditable]:not([contenteditable="false"]), [role="textbox"], [role="combobox"]';

    document.addEventListener('keydown', event => {
        if (event.defaultPrevented || event.repeat || event.isComposing ||
            event.ctrlKey || event.altKey || event.metaKey || event.shiftKey || !/^[a-z0-9]$/i.test(event.key)) return;
        if (event.target instanceof Element && event.target.closest(typing)) return;
        if (document.querySelector('dialog[open], .modal.show, [aria-modal="true"]')) return;

        const key = event.key.toLowerCase();
        const candidates = document.querySelectorAll('[data-lots-shortcut-scope] .lots-action-button[data-lots-classic-key]');
        for (const button of candidates) {
            if (button.dataset.lotsClassicKey !== key || button.disabled || button.getClientRects().length === 0) continue;
            event.preventDefault();
            button.click();
            return;
        }
    });
})();
