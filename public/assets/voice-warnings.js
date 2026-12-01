(() => {
    let busy = false;

    async function check() {
        if (busy || document.hidden) return;
        busy = true;

        try {
            const r = await fetch('/warning.php?status=1', {
                credentials: 'same-origin',
                cache: 'no-store'
            });

            if (!r.ok) return;

            const data = await r.json();

            if (data.pending === true) {
                location.replace('/warning.php');
            }
        } catch {
            // 一時的な通信障害では現在の画面を維持。
        } finally {
            busy = false;
        }
    }

    setInterval(check, 5000);

    document.addEventListener('visibilitychange', () => {
        if (!document.hidden) void check();
    });

    void check();
})();
