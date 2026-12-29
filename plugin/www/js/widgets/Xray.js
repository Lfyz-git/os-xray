export default class Xray extends BaseTableWidget {
    constructor() {
        super();
        this.tickTimeout = 10;
        this.panelId = 'xray-panel-' + crypto.getRandomValues(new Uint32Array(4)).join('-');
        this.previous = new Map();
        this.views = new Map();
        this.expanded = new Set();
    }

    getGridOptions() {
        return {sizeToContent: 450};
    }

    getMarkup() {
        return $('<div style="overflow-wrap:anywhere;text-align:left;padding:4px">').attr('id', this.panelId).text('Loading Xray…');
    }

    onMarkupRendered() {
        // WidgetInstance serializes getMarkup() before mounting a new DOM node.
        const panel = document.getElementById(this.panelId);
        if (!panel) throw new Error('Xray widget panel not mounted');
        if (this.panel) {
            this.forgetViews();
            this.previous.clear();
        }
        this.panel = $(panel);
    }

    counter(value) {
        return typeof value === 'string' && /^\d{1,20}$/.test(value) ||
            Number.isSafeInteger(value) && value >= 0;
    }

    delta(key, sample, time, next) {
        if (!Number.isSafeInteger(time) || time <= 0) return null;
        const old = this.previous.get(key);
        next.set(key, {...sample, time});
        if (!old || time <= old.time || time - old.time > 35) return null;
        const diff = k => this.counter(sample[k]) && this.counter(old[k]) ?
            BigInt(sample[k]) - BigInt(old[k]) : null;
        const up = diff('up'), down = diff('down');
        if ((up !== null && up < 0n) || (down !== null && down < 0n)) return null;
        return {up, down, seconds: time - old.time};
    }

    activity(row, node, time, next) {
        if (!row.core || row.metrics !== 'live' || !row.generation) return null;
        return this.delta(JSON.stringify(['node', row.id, row.generation, node.id, node.name]),
            node, time, next);
    }

    tunnelActivity(row, next) {
        const tunnel = row.tunnel;
        if (!row.core || !row.tun || !tunnel?.generation) return null;
        return this.delta(JSON.stringify(['tunnel', row.id, tunnel.generation]),
            tunnel, tunnel.sample, next);
    }

    rate(delta, seconds) {
        if (delta === null || delta === undefined || !seconds) return '—';
        const bits = Number(delta) * 8 / seconds;
        if (bits === 0) return '0 bit/s';
        const units = ['bit/s', 'kbit/s', 'Mbit/s', 'Gbit/s', 'Tbit/s', 'Pbit/s', 'Ebit/s'];
        const power = Math.max(0, Math.min(units.length - 1, Math.floor(Math.log10(bits) / 3)));
        const value = Number((bits / 1000 ** power).toPrecision(3));
        return value + ' ' + units[power];
    }

    total(value) {
        if (!this.counter(value)) return '—';
        const units = ['B', 'KiB', 'MiB', 'GiB', 'TiB', 'PiB', 'EiB'];
        const bytes = Number(value);
        const power = bytes === 0 ? 0 : Math.min(units.length - 1, Math.floor(Math.log(bytes) / Math.log(1024)));
        return Number((bytes / 1024 ** power).toPrecision(3)) + ' ' + units[power];
    }

    probe(n, time) {
        if (!Number.isSafeInteger(n.probes) || n.probes <= 0 ||
            !Number.isSafeInteger(n.failed) || n.failed < 0 || n.failed > n.probes) {
            return {status: 'No probe data', tone: 'neutral', detail: 'Health, latency and loss unavailable'};
        }
        const age = time - n.probeTime;
        const valid = Number.isSafeInteger(n.probeTime) && n.probeTime > 0 &&
            age >= 0 && Number.isSafeInteger(n.window) && n.window > 0;
        const fresh = valid && age <= n.window;
        const status = !valid ? 'Freshness unknown' : !fresh ? 'Stale' :
            n.failed === n.probes ? 'All probes failed' : n.failed > 0 ? 'Probe failures' : 'Probes OK';
        const tone = !fresh ? 'neutral' : n.failed === n.probes ? 'danger' :
            n.failed > 0 ? 'warning' : 'success';
        const ratio = (100 * n.failed / n.probes).toFixed(1);
        const detail = 'Latency ' + (n.delay ?? '—') + (n.delay == null ? '' : ' ms') +
            ' · Loss ' + ratio + '% (' + n.failed + '/' + n.probes + ')' +
            (valid ? ' · Last sample ' + age + 's ago' : '');
        return {status, tone, detail};
    }

    element(tag, value, style) {
        const el = $('<' + tag + '>');
        if (value !== undefined) el.text(value);
        if (style) el.attr('style', style);
        return el;
    }

    badge(value, tone) {
        const colors = {success: '#166534', danger: '#b91c1c', warning: '#92400e',
            neutral: '#475569', info: '#1e40af'};
        return this.element('span', value, 'display:inline-block;padding:2px 6px;margin:1px 3px 1px 0;' +
            'border-radius:4px;font-size:11px;line-height:1.4;color:#fff;background:' + colors[tone]);
    }

    state(name, value, enabled) {
        return this.badge(name + ' ' + (value === true ? 'running' : value === false ? 'stopped' : 'unknown'),
            value === true ? 'success' : value === false && enabled ? 'danger' : 'neutral');
    }

    block(label, value) {
        const block = this.element('div', undefined, 'padding:5px 0;border-top:1px solid rgba(128,128,128,.25)');
        return block.append(this.element('div', label, 'font-size:11px;opacity:.8'),
            this.element('div', value, 'font-weight:600;overflow-wrap:anywhere'));
    }

    rates(label, delta) {
        const block = this.element('div', undefined, 'padding:5px 0;border-top:1px solid rgba(128,128,128,.25)');
        block.append(this.element('div', label, 'font-size:11px;opacity:.8'));
        const grid = this.element('div', undefined, 'display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:4px');
        for (const [direction, key, color] of [['↑ Upload', 'up', '#2563eb'], ['↓ Download', 'down', '#059669']]) {
            const cell = this.element('div', undefined, 'border-left:3px solid ' + color + ';padding:3px 5px;' +
                'min-width:0;background:rgba(128,128,128,.08);font-variant-numeric:tabular-nums');
            cell.append(this.element('div', direction, 'font-size:11px;opacity:.85'),
                this.element('div', this.rate(delta?.[key], delta?.seconds), 'font-weight:700;overflow-wrap:anywhere'));
            grid.append(cell);
        }
        return block.append(grid);
    }

    openKey(id) {
        return 'os-xray:details:' + String(this.id ?? '') + ':' + id;
    }

    savedOpen(id) {
        if (this.expanded.has(id)) return true;
        try { return sessionStorage.getItem(this.openKey(id)) === '1'; }
        catch { return false; }
    }

    saveOpen(id, open) {
        if (open) this.expanded.add(id);
        else this.expanded.delete(id);
        try { sessionStorage.setItem(this.openKey(id), open ? '1' : '0'); }
        catch { /* Storage is optional; the current DOM still preserves state. */ }
    }

    view(id) {
        if (this.views.has(id)) return this.views.get(id);
        const root = this.element('section', undefined, 'margin:0 0 7px;padding:7px;border:1px solid rgba(128,128,128,.3);' +
            'border-radius:5px;text-align:left;overflow-wrap:anywhere');
        const overview = this.element('div');
        const details = this.element('details', undefined, 'border-top:1px solid rgba(128,128,128,.25);padding-top:5px');
        details.attr('data-id', id).prop('open', this.savedOpen(id));
        details.on('toggle', () => this.saveOpen(id, details.prop('open')));
        const summary = this.element('summary', undefined, 'cursor:pointer;font-weight:600;font-size:12px');
        const body = this.element('div', undefined, 'padding-top:5px;max-height:360px;overflow-y:auto');
        details.append(summary, body);
        root.append(overview, details);
        const view = {root, overview, details, summary, body};
        this.views.set(id, view);
        this.panel.append(root);
        return view;
    }

    forgetViews() {
        for (const [id, view] of this.views) {
            this.saveOpen(id, view.details.prop('open'));
        }
        this.views.clear();
    }

    renderInstance(row, time, next) {
        const view = this.view(row.id);
        const overview = view.overview.empty();
        const body = view.body.empty();
        const title = this.element('div', row.name, 'font-weight:700;font-size:14px;margin-bottom:3px');
        const states = this.element('div', undefined, 'display:flex;flex-wrap:wrap;margin-bottom:4px');
        states.append(this.state('Xray', row.core, row.enabled), this.state('TUN', row.tun, row.enabled));
        if (!row.enabled) states.append(this.badge('Disabled', 'neutral'));
        if (row.core && !row.confirmed) states.append(this.badge('Settings unverified', 'warning'));
        overview.append(title, states);
        const mode = row.balance || (row.nodes.length ? row.nodes[0].name : 'Unavailable');
        const label = row.balance ? 'Balancer' : 'Default node';
        overview.append(this.block((row.core === true ? 'Applied ' : 'Configured ') + label.toLowerCase(), mode));
        if (row.source) overview.append(this.block('Subscription', row.source));
        overview.append(this.rates('TUN traffic', this.tunnelActivity(row, next)));
        if (!row.tunnel && row.tun) overview.append(this.element('div', 'Interface counters unavailable', 'font-size:11px;opacity:.8'));
        if (row.core && !row.confirmed) body.append(this.block('Configured (not verified as applied)', row.configured || 'Unknown'));
        if (row.balance) body.append(this.element('div', 'Balancer selection and fallback activation unknown', 'font-size:11px;opacity:.8'));
        const telemetry = row.metrics === 'live' ? 'Node telemetry: live' : 'Node telemetry: ' + (row.metrics || 'unavailable');
        overview.append(this.element('div', telemetry, 'font-size:11px;opacity:.85;margin-top:3px'));
        const activity = row.nodes.map(n => this.activity(row, n, row.sample ?? time, next));
        const active = row.nodes.filter((n, i) => (activity[i]?.up ?? 0n) > 0n || (activity[i]?.down ?? 0n) > 0n);
        if (row.balance && active.length) overview.append(this.block('Observed outbound bytes changed', active.map(n => n.name).join(', ')));
        body.append(this.element('div', 'Node counters may include probes; TUN traffic is interface throughput, not a speed test.',
            'font-size:11px;opacity:.8'));
        for (const [i, n] of row.nodes.entries()) {
            const delta = activity[i];
            const card = this.element('div', undefined, 'border:1px solid rgba(128,128,128,.25);border-radius:4px;padding:5px;margin-top:5px');
            card.append(this.element('div', n.name, 'font-weight:700;overflow-wrap:anywhere'));
            const badges = this.element('div', undefined, 'display:flex;flex-wrap:wrap');
            if (!row.balance) badges.append(this.badge('Default', 'info'));
            if (n.member) badges.append(this.badge('Member', 'info'));
            if (n.fallback) badges.append(this.badge('Fallback', 'warning'));
            if ((delta?.up ?? 0n) > 0n || (delta?.down ?? 0n) > 0n) badges.append(this.badge('Bytes changed', 'success'));
            const probe = this.probe(n, time);
            badges.append(this.badge(probe.status, probe.tone));
            card.append(badges, this.element('div', probe.detail, 'font-size:11px;opacity:.85;margin:3px 0'));
            card.append(this.rates('Outbound traffic', delta));
            const total = this.element('div', 'Total ↑ ' + this.total(n.up) + ' · ↓ ' + this.total(n.down),
                'font-size:11px;opacity:.85');
            total.attr('title', 'Upload: ' + (this.counter(n.up) ? n.up + ' B' : 'unavailable') +
                '; Download: ' + (this.counter(n.down) ? n.down + ' B' : 'unavailable'));
            card.append(total);
            body.append(card);
        }
        view.summary.text('Node details (' + row.nodes.length + ')');
    }

    render(data, next) {
        const valid = data.instances.filter(row => row && typeof row.id === 'string' &&
            typeof row.name === 'string' && Array.isArray(row.nodes) &&
            row.nodes.every(n => n && typeof n.name === 'string'));
        const ids = new Set(valid.map(row => row.id));
        for (const [id, view] of this.views) {
            if (!ids.has(id)) {
                view.root.remove();
                this.views.delete(id);
                this.expanded.delete(id);
            }
        }
        if (!this.views.size) this.panel.empty();
        for (const row of valid) this.renderInstance(row, data.time, next);
        if (!valid.length) this.panel.text(data.instances.length ? 'Instance data unavailable' : 'No Xray instances configured');
    }

    onWidgetClose() {
        this.closed = true;
        this.request?.abort();
        this.forgetViews();
        this.expanded.clear();
        this.panel = null;
        super.onWidgetClose();
    }

    onVisibilityChanged(visible) {
        this.hidden = !visible;
        if (!visible) {
            this.request?.abort();
            this.previous.clear();
            this.forgetViews();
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
            this.render(data, next);
            this.previous = next;
        } catch {
            this.previous.clear();
            this.forgetViews();
            if (!this.closed && !this.hidden) this.panel.text('Xray status unavailable · previous data stale');
        } finally {
            clearTimeout(timer);
            this.request = null;
        }
    }
}
