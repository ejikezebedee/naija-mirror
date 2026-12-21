(() => {
    'use strict';
    const root = document.querySelector('.updates[data-version]');
    if (!root || !window.fetch || !window.AbortController) return;
    const link = root.querySelector('#update-link');
    const status = root.querySelector('#update-status');
    const original = status.textContent;
    let pending = false;
    async function check() {
        if (document.hidden || pending || !link.hidden) return;
        pending = true;
        const controller = new AbortController();
        const timeout = setTimeout(() => controller.abort(), 10000);
        try {
            const response = await fetch('?check=1', {
                cache: 'no-store', signal: controller.signal, redirect: 'error'
            });
            const version = response.ok ? await response.text() : '';
            if (!/^[a-f0-9]{64}$/.test(version)) throw new Error();
            if (version !== root.dataset.version) {
                status.textContent = 'The edition has changed. Your reading position is unchanged.';
                link.hidden = false;
            } else if (status.textContent !== original) {
                status.textContent = original;
            }
        } catch {
            status.textContent = 'Update check delayed. The current list is still available.';
        } finally {
            clearTimeout(timeout);
            pending = false;
        }
    }
    setInterval(check, 120000);
    document.addEventListener('visibilitychange', check);
})();
