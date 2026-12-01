(() => {
    const log = document.querySelector<HTMLElement>(".chat-log");

    const form = Array.from(document.forms).find(f =>
        f.querySelector('input[name="action"][value="send"]')
    );

    if (!log || !form) return;

    const input = form.querySelector<HTMLTextAreaElement>(
        'textarea[name="body"]'
    );

    const button = form.querySelector<HTMLButtonElement>(
        'button'
    );

    if (!input || !button) return;

    const notice = document.createElement("span");

    notice.className = "chat-send-notice";
    notice.setAttribute("role", "status");

    button.insertAdjacentElement("afterend", notice);

    let sending = false;
    let updating = false;
    let revision = 0;

    const interval = 3000;

    function scrollBottom() {
        log!.scrollTop = log!.scrollHeight;
    }

    function nearBottom() {
        return log!.scrollHeight
            - log!.scrollTop
            - log!.clientHeight < 48;
    }

    async function update(forceBottom = false) {
        if (updating || sending || document.hidden) return;

        updating = true;
        const currentRevision = revision;

        try {
            const response = await fetch(location.href, {
                credentials: "same-origin",
                cache: "no-store"
            });

            if (!response.ok) return;

            if (currentRevision !== revision) return;

            if (response.redirected) {
                location.assign(response.url);
                return;
            }

            const html = await response.text();

            if (currentRevision !== revision || sending) return;

            const page = new DOMParser()
                .parseFromString(html, "text/html");

            const next = page.querySelector(".chat-log");

            if (!next) {
                location.reload();
                return;
            }

            const bottom = nearBottom() || forceBottom;
            const previousScroll = log!.scrollTop;

            if (log!.innerHTML !== next.innerHTML) {

                log!.replaceChildren(
                    ...Array.from(next.childNodes)
                );

                log!.scrollTop = bottom
                    ? log!.scrollHeight
                    : previousScroll;
            }

            const members = document.querySelector(".member-list");
            const nextMembers = page.querySelector(".member-list");

            if (
                members && nextMembers &&
                members.innerHTML !== nextMembers.innerHTML
            ) {
                members.replaceChildren(
                    ...Array.from(nextMembers.childNodes)
                );
            }

        } catch {
            // 一時的な通信エラーでは画面を維持
        } finally {
            updating = false;
        }
    }

    form.addEventListener("submit", async event => {
        event.preventDefault();

        if (sending) return;

        const original = input.value;
        const body = original.trim();

        if (!body) {
            notice.textContent =
                "メッセージを入力してください。";

            input.focus();
            return;
        }

        sending = true;
        revision++;

        button.disabled = true;
        button.textContent = "送信中";

        notice.textContent = "";

        let success = false;

        try {
            const data = new FormData(form);

            data.set("async", "1");

            const response = await fetch(form.getAttribute("action") || location.href, {
                method: "POST",
                body: data,
                credentials: "same-origin",
                cache: "no-store"
            });

            if (
                !response.headers.get("content-type")
                    ?.includes("application/json")
            ) {
                throw new Error(
                    "送信結果を確認できませんでした。"
                );
            }

            const result = await response.json();

            if (!response.ok || result.ok !== true) {
                notice.textContent =
                    result.message || "送信できませんでした。";

                return;
            }

            if (input.value === original) {
                input.value = "";
            }

            success = true;

        } catch {
            notice.textContent =
                "送信結果を確認できません。履歴を確認してください。";
        } finally {
            sending = false;
            button.disabled = false;
            button.textContent = "送信";

            await update(success);
        }
    });

    async function loop() {
        await update();
        window.setTimeout(loop, interval);
    }

    document.addEventListener("visibilitychange", () => {
        if (!document.hidden) void update();
    });

    scrollBottom();

    window.setTimeout(loop, interval);
})();
