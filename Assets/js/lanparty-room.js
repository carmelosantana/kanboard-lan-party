(() => {
    'use strict';
    for (const form of document.querySelectorAll('[data-lp-handoff]')) {
        const button = form.querySelector('button');
        const life = Math.max(0, Math.min(30, Number(form.dataset.seconds) || 0)) * 1000;
        const notice = form.querySelector('[data-countdown]');
        const start = performance.getEntriesByType?.('navigation')[0]?.responseStart || performance.now();
        const deadline = start + life;
        let sent = false;
        function tick() {
            const remaining = deadline - performance.now();
            if (remaining <= 0) {
                button.disabled = true;
                notice.textContent = form.dataset.expired;
                return;
            }
            notice.textContent = form.dataset.held.replace('%d', String(Math.ceil(remaining / 1000)));
            setTimeout(tick, Math.min(1000, remaining));
        }
        tick();
        form.addEventListener('submit', event => {
            if (sent || performance.now() >= deadline) event.preventDefault();
            sent = true;
            button.disabled = true;
        });
    }
})();
