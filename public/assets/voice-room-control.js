"use strict";
// VOICE_ROOM_CONTROL_V1: membership check, no credential or content logging.
(() => {
    const log = document.querySelector(".chat-log[data-room-access]");
    if (!log)
        return;
    const rid = Number(log.dataset.roomAccess);
    if (!Number.isSafeInteger(rid) || rid <= 0)
        return;
    let busy = false;
    const check = async () => {
        if (busy || document.hidden)
            return;
        busy = true;
        try {
            const response = await fetch(`/rooms.php?room=${rid}&room_access=1`, { cache: "no-store", credentials: "same-origin" });
            if (response.redirected) {
                location.reload();
                return;
            }
            if (!response.ok || !(response.headers.get("content-type") || "").includes("application/json"))
                return;
            const data = await response.json();
            if (typeof data === "object" && data !== null && "joined" in data && data.joined === false) {
                location.replace(`/rooms.php?room=${rid}`);
            }
        }
        catch { /* temporary network error: retry next interval */ }
        finally {
            busy = false;
        }
    };
    window.setInterval(() => { void check(); }, 5000);
    document.addEventListener("visibilitychange", () => { if (!document.hidden)
        void check(); });
})();
