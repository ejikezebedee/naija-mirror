(() => {
    'use strict';
    const panel = document.getElementById('monitor-content');
    const refresh = document.getElementById('monitor-refresh');
    const status = document.getElementById('monitor-status');
    if (!panel || !refresh || !status) return;
    let pending = false;
    let timer;
    let last = '';
    async function update() {
        if (pending || document.hidden) return;
        pending = true;
        clearTimeout(timer);
        const controller = new AbortController();
        const abort = setTimeout(() => controller.abort(), 18000);
        try {
            const response = await fetch(refresh.href, {
                cache: 'no-store', credentials: 'same-origin', mode: 'same-origin',
                redirect: 'error', signal: controller.signal,
            });
            if (!response.ok) throw new Error();
            const fragment = new DOMParser().parseFromString(await response.text(), 'text/html');
            const snapshot = fragment.querySelector('[data-newsroom-snapshot]');
            if (!snapshot) throw new Error();
            const scroll = Array.from(panel.querySelectorAll('.table-scroll'), el => el.scrollLeft);
            panel.replaceChildren(snapshot);
            panel.querySelectorAll('.table-scroll').forEach((el, i) => { el.scrollLeft = scroll[i] || 0; });
            last = snapshot.dataset.newsroomSnapshot + ' UTC';
            status.textContent = 'Updated ' + last + ' · Refreshes every 45 seconds.';
        } catch {
            status.textContent = 'Update unavailable. ' + (last ? 'Showing results from ' + last + '. ' : '') + 'Retrying in 45 seconds.';
        } finally {
            clearTimeout(abort);
            pending = false;
            timer = setTimeout(update, 45000);
        }
    }
    refresh.addEventListener('click', event => { event.preventDefault(); update(); });
    document.addEventListener('visibilitychange', update);
    update();
})();
