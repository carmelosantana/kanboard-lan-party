(function () {
    'use strict';
    const game = document.querySelector('[data-lp-social]');
    const live = document.querySelector('[data-lp-inbox]');
    let busy = false;

    function expire(root, started) {
        for (const item of root.querySelectorAll('[data-lp-ttl]')) {
            const delay = Number(item.dataset.lpTtl) * 1000 - (performance.now() - started);
            if (delay > 0) setTimeout(() => { item.hidden = true; }, delay);
            else item.hidden = true;
        }
    }

    async function refresh() {
        if (busy || document.hidden) return;
        busy = true;
        try {
            if (game && document.querySelector('.lp-overlay-frame')) {
                const {lpSocial, slug, csrf} = game.dataset;
                await fetch(lpSocial, {
                    method:'POST', credentials:'same-origin',
                    body:new URLSearchParams({command:'refresh', slug, csrf_token:csrf})
                });
            }
            if (live) {
                const started = performance.now();
                const response = await fetch(live.dataset.lpInbox, {credentials:'same-origin', cache:'no-store'});
                const next = response.ok && new DOMParser().parseFromString(await response.text(),'text/html')
                    .querySelector('[data-lp-inbox]');
                if (!next) throw new Error();
                live.replaceChildren(...next.childNodes);
                expire(live, started);
            }
        } catch {
            if (live) live.replaceChildren();
        } finally {
            busy = false;
        }
    }

    expire(document, 0);
    setInterval(refresh, 20000);
    document.addEventListener('visibilitychange', refresh);
    document.addEventListener('click', event => {
        if (game && event.target.closest('.lp-play')) setTimeout(refresh, 0);
    });
})();
