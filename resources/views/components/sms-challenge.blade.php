@once
<script>
(() => {
    const sitekey = @json(config('services.turnstile.site_key'));
    const failure = () => Response.json({
        ok: false, message: 'Не вдалося пройти перевірку. Спробуйте ще раз.'
    }, {status: 422});

    async function challenge() {
        if (!sitekey || document.getElementById('sms-challenge')) return null;
        const dialog = document.createElement('dialog');
        dialog.id = 'sms-challenge';
        dialog.style.cssText = 'margin:auto;padding:12px;border-radius:12px;max-width:96vw';
        dialog.innerHTML = '<div>Перевірка безпеки</div><div></div><button type="button">Скасувати</button>';
        document.body.append(dialog);
        dialog.showModal();
        let widget;
        let timer;
        try {
            return await new Promise(resolve => {
                dialog.oncancel = dialog.querySelector('button').onclick = () => resolve(null);
                timer = setTimeout(() => resolve(null), 90000);
                const render = () => {
                    if (!dialog.isConnected) return;
                    try {
                        widget = window.turnstile.render(dialog.children[1], {
                            sitekey, action: 'sms', size: 'compact',
                            callback: resolve,
                            'error-callback': () => resolve(null),
                            'expired-callback': () => resolve(null),
                        });
                    } catch { resolve(null); }
                };
                if (window.turnstile) return window.turnstile.ready(render);
                const url = 'https://challenges.cloudflare.com/turnstile/v0/api.js';
                let script = document.querySelector('script[src^="' + url + '"]');
                if (!script) {
                    script = document.createElement('script');
                    script.src = url + '?render=explicit';
                    document.head.append(script);
                }
                script.addEventListener('load', render, {once: true});
                script.addEventListener('error', () => {
                    script.remove();
                    resolve(null);
                }, {once: true});
            });
        } finally {
            clearTimeout(timer);
            dialog.close();
            dialog.remove();
            if (widget != null) window.turnstile.remove(widget);
        }
    }

    window.smsFetch = async (url, options) => {
        const token = await challenge().catch(() => null);
        if (!token) return failure();
        const headers = new Headers(options.headers);
        headers.set('X-SMS-Turnstile', token);
        return fetch(url, {...options, headers});
    };
})();
</script>
@endonce
