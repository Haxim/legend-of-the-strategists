(() => {
    const key = 'lots-game-theme';
    const modes = ['system', 'light', 'dark'];
    let mode = 'system';
    try {
        const saved = localStorage.getItem(key);
        if (modes.includes(saved)) mode = saved;
    } catch {
        // The default follows the OS when storage is unavailable.
    }

    const apply = () => {
        document.documentElement.dataset.lotsTheme = mode;
        const button = document.querySelector('[data-lots-theme-toggle]');
        if (button) {
            button.hidden = false;
            button.textContent = 'Theme: ' + mode[0].toUpperCase() + mode.slice(1);
        }
    };

    apply();
    document.addEventListener('DOMContentLoaded', apply);
    document.addEventListener('turbo:load', apply);
    document.addEventListener('click', (event) => {
        if (!event.target.closest('[data-lots-theme-toggle]')) return;
        mode = modes[(modes.indexOf(mode) + 1) % modes.length];
        try { localStorage.setItem(key, mode); } catch { /* This tab still updates. */ }
        apply();
    });
})();
