(() => {

    const panel = document.getElementById('voice-system');

    if (!panel) return;

    const details = panel.closest('details');

    type Pair = [number, number] | null;

    interface Snapshot {
        ts: number;
        cpu: Record<string, number | null>;
        memory: {
            total: number;
            used: number;
            swap_total: number;
            swap_used: number;
        };
        disk: {
            total: number;
            used: number;
            io: Pair;
        };
        net: {
            interface: string;
            speed: Pair;
        };
        load: number[];
        uptime: number;
        processes: {
            pid: number;
            name: string;
            cpu: number | null;
            ram: number;
        }[];
        services: Record<string, string>;
        db_bytes?: number;
    }

    const cpuHistory: number[] = [];
    const rxHistory: number[] = [];
    const txHistory: number[] = [];

    let lastTs = 0;
    let timer = 0;
    let generation = 0;
    let controller: AbortController | null = null;

    function text(id: string, value: string): void {
        const el = document.getElementById(id);
        if (el) el.textContent = value;
    }

    function progress(id: string, value: number): void {
        const el = document.getElementById(id);

        if (el instanceof HTMLProgressElement) {
            el.value = Math.max(0, Math.min(100, value));
        }
    }

    function pct(used: number, total: number): number {
        return total > 0 ? used / total * 100 : 0;
    }

    function bytes(n: number): string {
        const units = ['B', 'KiB', 'MiB', 'GiB', 'TiB'];
        let i = 0;

        while (n >= 1024 && i < units.length - 1) {
            n /= 1024;
            i++;
        }

        return n.toFixed(1) + ' ' + units[i];
    }

    function rate(n: number | undefined): string {
        return n === undefined ? '---' : bytes(n) + '/s';
    }

    function push(list: number[], n: number): void {
        list.push(n);
        if (list.length > 120) list.shift();
    }

    function graph(
        id: string,
        series: { values: number[]; color: string }[],
        max: number,
        network = false
    ): void {

        const c = document.getElementById(id);

        if (!(c instanceof HTMLCanvasElement)) return;

        const w = c.clientWidth;
        const h = c.clientHeight;

        if (!w || !h) return;

        const dpr = Math.min(window.devicePixelRatio || 1, 2);

        c.width = w * dpr;
        c.height = h * dpr;

        const ctx = c.getContext('2d');

        if (!ctx) return;

        ctx.scale(dpr, dpr);

        const gw = Math.max(1, w - 75);
        const gh = h - 12;

        ctx.fillStyle = '#080303';
        ctx.fillRect(0, 0, w, h);

        ctx.font = '10px monospace';

        for (let i = 0; i <= 4; i++) {

            const y = 5 + i * (gh - 5) / 4;

            ctx.strokeStyle = '#381818';
            ctx.beginPath();
            ctx.moveTo(0, y);
            ctx.lineTo(gw, y);
            ctx.stroke();

            ctx.fillStyle = '#AA7777';

            const value = max * (1 - i / 4);

            ctx.fillText(
                network ? bytes(value) : Math.round(value) + '%',
                gw + 5,
                y + 4
            );
        }

        for (let i = 0; i <= 12; i++) {

            const x = gw * i / 12;

            ctx.strokeStyle = '#301212';
            ctx.beginPath();
            ctx.moveTo(x, 5);
            ctx.lineTo(x, gh);
            ctx.stroke();
        }

        for (const s of series) {

            ctx.beginPath();

            s.values.forEach((v, i) => {

                const x = gw -
                    (s.values.length - 1 - i) * gw / 119;

                const y = gh -
                    Math.min(max, Math.max(0, v)) / max * (gh - 5);

                if (i === 0) ctx.moveTo(x, y);
                else ctx.lineTo(x, y);
            });

            ctx.strokeStyle = s.color;
            ctx.lineWidth = 1.5;
            ctx.stroke();
        }
    }

    function draw(): void {

        graph('vs-cpu-graph', [
            { values: cpuHistory, color: '#FF3030' }
        ], 100);

        graph('vs-net-graph', [
            { values: rxHistory, color: '#FF3030' },
            { values: txHistory, color: '#FFAAAA' }
        ], Math.max(1024, ...rxHistory, ...txHistory), true);
    }

    function render(d: Snapshot): void {

        const fresh = Date.now() / 1000 - d.ts < 8;

        text('vs-state', fresh ? '● LIVE' : '● STALE DATA');

        text('vs-cpu', d.cpu.cpu == null
            ? '---' : d.cpu.cpu.toFixed(1) + '%');

        const coreBox = document.getElementById('vs-cores');

        if (coreBox) {

            coreBox.replaceChildren();

            for (const [name, value] of Object.entries(d.cpu)) {

                if (name === 'cpu') continue;

                const row = document.createElement('div');
                row.className = 'vs-core';

                const label = document.createElement('span');
                label.textContent = 'CORE ' + name.slice(3);

                const bar = document.createElement('progress');
                bar.max = 100;
                bar.value = value ?? 0;

                const num = document.createElement('span');
                num.textContent = value == null
                    ? '---' : value.toFixed(1) + '%';

                row.append(label, bar, num);
                coreBox.append(row);
            }
        }

        text('vs-load', d.load.map(v => v.toFixed(2)).join(' / '));

        text('vs-uptime',
            Math.floor(d.uptime / 86400) + 'd ' +
            Math.floor(d.uptime % 86400 / 3600) + 'h ' +
            Math.floor(d.uptime % 3600 / 60) + 'm'
        );

        text('vs-ram',
            bytes(d.memory.used) + ' / ' + bytes(d.memory.total));

        progress('vs-ram-bar',
            pct(d.memory.used, d.memory.total));

        text('vs-swap',
            bytes(d.memory.swap_used) + ' / ' +
            bytes(d.memory.swap_total));

        progress('vs-swap-bar',
            pct(d.memory.swap_used, d.memory.swap_total));

        text('vs-disk',
            bytes(d.disk.used) + ' / ' + bytes(d.disk.total));

        progress('vs-disk-bar', pct(d.disk.used, d.disk.total));

        text('vs-read', rate(d.disk.io?.[0]));
        text('vs-write', rate(d.disk.io?.[1]));

        text('vs-interface', d.net.interface || 'UNKNOWN');
        text('vs-rx', rate(d.net.speed?.[0]));
        text('vs-tx', rate(d.net.speed?.[1]));

        const table = document.getElementById('vs-processes');

        if (table) {

            table.replaceChildren();

            for (const p of d.processes) {

                const row = document.createElement('tr');

                for (const value of [
                    String(p.pid),
                    p.name,
                    p.cpu == null ? '---' : p.cpu.toFixed(1),
                    bytes(p.ram)
                ]) {
                    const td = document.createElement('td');
                    td.textContent = value;
                    row.append(td);
                }

                table.append(row);
            }
        }

        const services = document.getElementById('vs-services');

        if (services) {

            services.replaceChildren();

            const values = {
                'Web API': 'active',
                'SQLite': d.db_bytes === undefined
                    ? 'unknown' : bytes(d.db_bytes),
                ...d.services
            };

            for (const [name, state] of Object.entries(values)) {

                const row = document.createElement('div');
                row.className = 'vs-line';

                const a = document.createElement('span');
                const b = document.createElement('strong');

                a.textContent = name;
                b.textContent = state === 'active'
                    ? 'ACTIVE' : state.toUpperCase();

                row.append(a, b);
                services.append(row);
            }
        }

        text('vs-updated',
            new Date(d.ts * 1000).toLocaleString('ja-JP'));

        if (fresh && d.ts !== lastTs) {

            if (d.cpu.cpu != null) push(cpuHistory, d.cpu.cpu);

            if (d.net.speed) {
                push(rxHistory, d.net.speed[0]);
                push(txHistory, d.net.speed[1]);
            }

            lastTs = d.ts;
        }

        draw();
    }

    function visible(): boolean {
        return !document.hidden && (!details || details.open);
    }

    async function poll(token: number): Promise<void> {

        if (!visible() || token !== generation) return;

        const request = new AbortController();
        controller = request;

        const timeout = window.setTimeout(
            () => request.abort(), 4000);

        try {

            const response = await fetch(
                '/admin.php?system_live=1',
                {
                    cache: 'no-store',
                    credentials: 'same-origin',
                    signal: request.signal,
                    redirect: 'error'
                }
            );

            if (!response.ok) throw new Error('API error');

            const data: Snapshot = await response.json();

            if (token === generation && visible()) {
                render(data);
            }

        } catch {

            if (token === generation) {
                text('vs-state', '● OFFLINE / AUTH ERROR');
            }

        } finally {

            window.clearTimeout(timeout);

            if (controller === request) controller = null;

            if (token === generation && visible()) {

                timer = window.setTimeout(
                    () => void poll(token), 1000);
            }
        }
    }

    function refresh(): void {

        generation++;

        window.clearTimeout(timer);
        controller?.abort();
        controller = null;

        if (visible()) {
            void poll(generation);
        } else {
            text('vs-state', 'PAUSED');
        }
    }

    details?.addEventListener('toggle', refresh);
    document.addEventListener('visibilitychange', refresh);
    window.addEventListener('resize', draw);

    refresh();

})();
