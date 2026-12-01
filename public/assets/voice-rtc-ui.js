"use strict";
(() => {
    const root = document.querySelector('[data-voice-panel]');
    if (!root)
        return;
    const status = root.querySelector('[data-voice-status]');
    const join = root.querySelector('[data-voice-join]');
    const leave = root.querySelector('[data-voice-leave]');
    const mic = root.querySelector('[data-voice-mic]');
    const speaker = root.querySelector('[data-voice-speaker]');
    const list = root.querySelector('[data-voice-list]');
    const count = root.querySelector('[data-voice-count]');
    // The locally pinned UMD SDK is supplied by the existing deployment.
    const sdk = window.LivekitClient;
    let room = null, busy = false, deaf = false, heartbeat;
    const audio = new Map();
    const volumes = new Map();
    async function api(action) {
        const response = await fetch('/voice-api.php', { method: 'POST', credentials: 'same-origin', cache: 'no-store', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: new URLSearchParams({ action, room_id: root.dataset.roomId, csrf: root.dataset.csrf }) });
        const data = await response.json();
        if (!response.ok)
            throw new Error(data.error || '音声通信エラー');
        return data;
    }
    const rows = new Map();
    function render() {
        const participants = room ? [room.localParticipant, ...room.remoteParticipants.values()] : [];
        count.textContent = `${participants.length} / 5 人`;
        const active = new Set();
        for (const p of participants) {
            const local = p === room.localParticipant;
            const key = String(p.identity);
            active.add(key);
            let li = rows.get(key);
            if (!li) {
                li = document.createElement('li');
                li.className = 'voice-person';
                const name = document.createElement('span');
                name.className = 'voice-person-name';
                const state = document.createElement('small');
                state.className = 'voice-person-state';
                const avatar = document.createElement('span');
                avatar.className = 'voice-avatar';
                const fallback = document.createElement('span');
                fallback.textContent = Array.from(String(p.name || '?'))[0] || '?';
                avatar.append(fallback);
                const match = /^voice-user-(0|[1-9][0-9]{0,5})$/.exec(key);
                if (match) {
                    const img = document.createElement('img');
                    img.alt = '';
                    img.decoding = 'async';
                    img.addEventListener('error', () => img.remove(), { once: true });
                    img.src = '/avatar.php?id=' + match[1];
                    avatar.append(img);
                }
                li.append(avatar, name, state);
                if (!local) {
                    const label = document.createElement('label');
                    label.className = 'voice-volume';
                    const volume = document.createElement('input');
                    volume.type = 'range';
                    volume.min = '0';
                    volume.max = '100';
                    volume.value = String(volumes.get(key) ?? 100);
                    const output = document.createElement('span');
                    output.textContent = volume.value + '%';
                    volume.oninput = () => { const v = Number(volume.value); volumes.set(key, v); output.textContent = v + '%'; for (const el of audio.get(key) ?? [])
                        el.volume = v / 100; };
                    label.append('音量 ', volume, output);
                    li.append(label);
                }
                rows.set(key, li);
                list.append(li);
            }
            li.querySelector('.voice-person-name').textContent = (p.name || p.identity) + (local ? '（自分）' : '');
            li.querySelector('.voice-person-state').textContent = p.isSpeaking ? '発話中' : p.isMicrophoneEnabled ? 'マイクON' : 'マイクOFF';
            li.classList.toggle('voice-speaking', !!p.isSpeaking);
            li.querySelector('input')?.setAttribute('aria-label', `${p.name || p.identity} の音量`);
        }
        for (const [key, li] of rows)
            if (!active.has(key)) {
                li.remove();
                rows.delete(key);
            }
        list.querySelectorAll('.voice-empty').forEach(el => el.remove());
        list.hidden = participants.length === 0;
        const enabled = !!room?.localParticipant.isMicrophoneEnabled;
        mic.querySelector('.voice-button-label').textContent = enabled ? 'マイク ON' : 'マイク OFF';
        mic.setAttribute('aria-pressed', String(enabled));
        speaker.querySelector('.voice-button-label').textContent = deaf ? 'スピーカー OFF' : 'スピーカー ON';
        speaker.setAttribute('aria-pressed', String(!deaf));
        root.classList.toggle('voice-connected', !!room);
    }
    async function stop(notify) {
        const old = room;
        room = null;
        window.clearInterval(heartbeat);
        heartbeat = undefined;
        if (old) {
            try {
                await old.disconnect();
            }
            catch { }
        }
        for (const elements of audio.values())
            for (const el of elements)
                el.remove();
        audio.clear();
        volumes.clear();
        deaf = false;
        join.disabled = true;
        leave.disabled = mic.disabled = speaker.disabled = true;
        render();
        if (notify) {
            try {
                await api('leave');
            }
            catch { }
        }
        await refresh();
    }
    async function refresh() {
        try {
            const s = await api('status');
            status.textContent = s.enabled ? 'ボイスチャット利用可能' : 'ボイスチャット準備中';
            join.disabled = !s.enabled || !sdk || busy || !!room;
        }
        catch {
            status.textContent = 'ボイスチャット利用不可';
            join.disabled = true;
        }
    }
    join.onclick = async () => {
        if (busy || room || !sdk)
            return;
        busy = true;
        join.disabled = true;
        try {
            const credentials = await api('join');
            if (!credentials.url || !credentials.token)
                throw new Error('参加認証失敗');
            const current = new sdk.Room();
            room = current;
            current.on(sdk.RoomEvent.TrackSubscribed, (track, _pub, participant) => {
                if (room !== current || track.kind !== 'audio')
                    return;
                const el = track.attach();
                el.autoplay = true;
                el.muted = deaf;
                el.volume = (volumes.get(participant.identity) ?? 100) / 100;
                el.hidden = true;
                root.append(el);
                if (!audio.has(participant.identity))
                    audio.set(participant.identity, new Set());
                audio.get(participant.identity).add(el);
            });
            current.on(sdk.RoomEvent.TrackUnsubscribed, (track) => { for (const el of track.detach()) {
                el.remove();
                for (const set of audio.values())
                    set.delete(el);
            } });
            for (const event of [sdk.RoomEvent.ParticipantConnected, sdk.RoomEvent.ParticipantDisconnected, sdk.RoomEvent.ActiveSpeakersChanged, sdk.RoomEvent.TrackMuted, sdk.RoomEvent.TrackUnmuted])
                current.on(event, render);
            current.on(sdk.RoomEvent.Disconnected, () => { if (room === current)
                void stop(true); });
            await current.connect(credentials.url, credentials.token);
            if (room !== current)
                return;
            status.textContent = '接続中';
            await current.startAudio().catch(() => { status.textContent = 'スピーカー操作で再生を許可してください'; });
            leave.disabled = speaker.disabled = false;
            mic.disabled = !!credentials.muted;
            heartbeat = window.setInterval(async () => { try {
                const s = await api('heartbeat');
                if (room !== current)
                    return;
                mic.disabled = !!s.muted;
                if (s.muted && current.localParticipant.isMicrophoneEnabled)
                    await current.localParticipant.setMicrophoneEnabled(false);
                render();
            }
            catch {
                if (room === current)
                    await stop(true);
            } }, 8000);
            render();
        }
        catch (e) {
            await stop(true);
            status.textContent = e instanceof Error ? e.message : '参加失敗';
        }
        finally {
            busy = false;
            if (!room) {
                const message = status.textContent;
                await refresh();
                if (message)
                    status.textContent = message;
            }
        }
    };
    leave.onclick = () => void stop(true);
    mic.onclick = async () => { if (!room || mic.disabled)
        return; try {
        await room.localParticipant.setMicrophoneEnabled(!room.localParticipant.isMicrophoneEnabled);
        render();
    }
    catch {
        status.textContent = 'マイクを利用できません';
    } };
    speaker.onclick = async () => { if (!room)
        return; deaf = !deaf; for (const set of audio.values())
        for (const el of set)
            el.muted = deaf; if (!deaf)
        await room.startAudio().catch(() => { }); render(); };
    window.addEventListener('pagehide', () => { if (room) {
        navigator.sendBeacon('/voice-api.php', new URLSearchParams({ action: 'leave', room_id: root.dataset.roomId, csrf: root.dataset.csrf }));
        void room.disconnect();
    } });
    render();
    void refresh();
})();
