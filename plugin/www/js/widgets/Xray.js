export default class Xray extends BaseTableWidget {
    constructor() {
        super();
        this.tickTimeout = 10;
        this.panelId = 'xray-panel-' + crypto.getRandomValues(new Uint32Array(4)).join('-');
        this.previous = new Map();
    }

    getGridOptions() {
        return {sizeToContent: 450};
    }

    getMarkup() {
        return $('<div style="overflow-wrap:anywhere">').attr('id', this.panelId).text('Loading Xray…');
    }

    onMarkupRendered() {
        // WidgetInstance serializes getMarkup() before mounting a new DOM node.
        const panel = document.getElementById(this.panelId);
        if (!panel) throw new Error('Xray widget panel not mounted');
        this.panel = $(panel);
    }

    activity(row, node, time, next) {
        if (!row.core || row.metrics !== 'live' || !row.generation) return 'unknown';
        const key = JSON.stringify([row.id, row.generation, node.id, node.name]);
        const old = this.previous.get(key);
        next.set(key, {...node, time});
        if (!old || time <= old.time || time - old.time > 35) return 'unknown';
        const counter = v => typeof v === 'string' && /^\d{1,20}$/.test(v) ||
            Number.isSafeInteger(v) && v >= 0;
        const delta = k => counter(node[k]) && counter(old[k]) ? BigInt(node[k]) - BigInt(old[k]) : null;
        const up = delta('up'), down = delta('down');
        if (up < 0 || down < 0) return 'unknown (reset)';
        if (up === null && down === null) return 'unknown';
        return `↑${up ?? '?'} ↓${down ?? '?'} B / ${time - old.time}s`;
    }

    probe(n, time) {
        if (!Number.isSafeInteger(n.probes) || n.probes <= 0 ||
            !Number.isSafeInteger(n.failed) || n.failed < 0 || n.failed > n.probes) {
            return 'health, latency and probe failures unknown';
        }
        const age = time - n.probeTime;
        const history = !Number.isSafeInteger(n.probeTime) || n.probeTime <= 0 ||
            age < 0 || !Number.isSafeInteger(n.window) || n.window <= 0 ? 'historical, freshness unknown' :
            age > n.window ? 'stale' : 'last sample ' + age + 's ago';
        const result = n.failed === n.probes ? 'all probes failed' : 'probe success recorded';
        const ratio = (100 * n.failed / n.probes).toFixed(1);
        return `${history} · ${result} · probes failed ${n.failed}/${n.probes} (${ratio}%) · mean ${n.delay ?? '?'} ms`;
    }

    describe(row, time, next) {
        const state = v => v === true ? 'running' : v === false ? 'stopped' : 'unknown';
        const mode = row.nodes?.length ? row.balance || 'default ' + row.nodes[0].name : 'configuration unavailable';
        const title = row.name + (row.enabled ? '' : ' (disabled)') +
            ' · Xray ' + state(row.core) + ' · TUN helper ' + state(row.tun) +
            (row.core === true ? ' · applied ' : row.core === false ? ' · configured ' : ' · ') + mode +
            (row.source ? ' · source ' + row.source : '') +
            (row.core && !row.confirmed ? ' · pending or unverified settings' : '') +
            ' · metrics ' + row.metrics;
        const lines = ['Tunnel connectivity and user traffic unknown. Counters may include probes. ? = unavailable.'];
        if (row.core && row.confirmed) lines.push('Source names reflect current labels for matched subscription IDs.');
        if (row.core && !row.confirmed) lines.push('Applied source unknown. Configured: ' + (row.configured || 'unknown'));
        if (row.balance) lines.push('Eligibility, selection and fallback activation unknown');
        const observed = [];
        for (const n of row.nodes || []) {
            const change = this.activity(row, n, row.sample ?? time, next);
            if (/[↑↓][1-9]/.test(change)) observed.push(n.name);
            const role = row.balance ? [n.member && 'member', n.fallback && 'fallback'].filter(Boolean).join(' + ') : 'default';
            lines.push(`${role} · ${n.name} · ${this.probe(n, time)} · total ↑${n.up ?? '?'} ↓${n.down ?? '?'} B · counter Δ ${change}`);
        }
        return {title: title + (observed.length ? ' · bytes changed on ' + observed.join(', ') : ''), lines};
    }

    onWidgetClose() {
        this.closed = true;
        this.request?.abort();
        this.panel = null;
        super.onWidgetClose();
    }

    onVisibilityChanged(visible) {
        this.hidden = !visible;
        if (!visible) {
            this.request?.abort();
            this.previous.clear();
            this.panel?.text('Waiting for fresh Xray status…');
        }
        super.onVisibilityChanged(visible);
    }

    async onWidgetTick() {
        if (!this.panel || this.request || this.closed || this.hidden) return;
        const request = this.request = new AbortController();
        const timer = setTimeout(() => request.abort(), 6000);
        try {
            const response = await fetch('/api/xray/service/dashboard', {
                signal: request.signal, cache: 'no-store', redirect: 'error',
                headers: {'X-Requested-With': 'XMLHttpRequest'}
            });
            if (!response.ok) throw Error();
            const data = await response.json();
            if (request.signal.aborted) throw Error();
            if (!Array.isArray(data.instances) || !Number.isInteger(data.time)) throw Error();
            const next = new Map();
            const items = data.instances.map(row => {
                if (!row || typeof row.name !== 'string' || !Array.isArray(row.nodes) ||
                    row.nodes.some(n => !n || typeof n.name !== 'string')) {
                    return $('<div>').text('Instance data unavailable');
                }
                const {title, lines} = this.describe(row, data.time, next);
                const open = this.panel.find('details').toArray().some(d => d.open && d.dataset.id === row.id);
                const item = $('<details>').attr('data-id', row.id).prop('open', open);
                item.append($('<summary style="cursor:pointer">').text(title));
                for (const line of lines) item.append($('<div class="small">').text(line));
                return item;
            });
            this.panel.empty().append(...items);
            if (!items.length) this.panel.text('No Xray instances configured');
            this.previous = next;
        } catch {
            this.previous.clear();
            if (!this.closed && !this.hidden) this.panel.text('Xray status unavailable · previous data stale');
        } finally {
            clearTimeout(timer);
            this.request = null;
        }
    }
}
