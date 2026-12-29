const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const code = fs.readFileSync(__dirname + '/../plugin/www/js/widgets/Xray.js', 'utf8');
const mounted = new Map();
class Element {
    constructor(markup = '') { this.children = []; this.value = ''; this.handlers = {}; this.markup = markup; this.scroll = 0; }
    attr(key, value) { this[key] = value; return this; }
    prop(key, value) {
        if (key === 'outerHTML') return '<div id="' + (this.id || '') + '">' + this.content + '</div>';
        if (arguments.length === 1) return this[key];
        this.attr(key, value);
        if (key === 'open') this.handlers.toggle?.();
        return this;
    }
    on(name, fn) { this.handlers[name] = fn; return this; }
    scrollTop(value) { if (!arguments.length) return this.scroll; this.scroll = value; return this; }
    get content() { return [this.value, ...this.children.map(c => c.content)].filter(Boolean).join(' '); }
    empty() { this.value = ''; this.children.forEach(c => { c.parent = null; }); this.children = []; return this; }
    text(value) { this.empty(); this.value = String(value); return this; }
    append(...items) {
        for (const item of items) {
            item.remove();
            item.parent = this;
            this.children.push(item);
        }
        return this;
    }
    remove() {
        if (this.parent) {
            this.parent.children = this.parent.children.filter(c => c !== this);
            this.parent = null;
        }
        return this;
    }
}
const requests = [];
const storage = new Map();
let timeout;
const Widget = vm.runInNewContext(code.replace('export default ', '') + '\nXray',
    {
        crypto: require('node:crypto').webcrypto,
        sessionStorage: {getItem: key => storage.get(key), setItem: (key, value) => storage.set(key, value)},
        document: {getElementById: id => mounted.get(id) || null},
        $: value => typeof value === 'string' ? new Element(value) : value,
        BaseTableWidget: class { setId(id) { this.id = id; } onMarkupRendered() {} onWidgetClose() {} onVisibilityChanged() {} },
        AbortController, setTimeout(fn) { timeout = fn; }, clearTimeout() {},
        fetch(url, {signal}) {
            return new Promise(resolve => requests.push({signal, resolve}));
        }
    });
const widget = new Widget();
const row = {id: 'i', name: 'VPN', enabled: true, core: true, tun: true, generation: 'pid1',
    confirmed: true, metrics: 'live', source: 'Feed', nodes: [{id: 0, name: 'Paris', up: 8, down: 9}]};
function tick(time) {
    const next = new Map();
    const delta = widget.activity(row, row.nodes[0], time, next);
    widget.previous = next;
    return delta;
}
assert.equal(tick(100), null);
assert.equal(tick(110).up, 0n);
row.nodes[0].down++;
assert.equal(tick(120).down, 1n);
row.nodes[0].up = 0;
assert.equal(tick(130), null);
row.generation = 'pid2';
assert.equal(tick(140), null);
row.nodes[0].up = '9007199254740993';
assert.equal(tick(150).up, 9007199254740993n);
row.nodes[0].up = '9007199254740994';
assert.equal(tick(160).up, 1n);
assert.equal(tick(300), null);
row.metrics = 'unavailable';
assert.equal(tick(310), null);
row.metrics = 'live';
row.core = false;
assert.equal(tick(320), null);
row.core = true;
assert.equal(tick(330), null);
row.nodes[0].up = row.nodes[0].down = null;
assert.equal(tick(340).up, null);
assert.equal(widget.probe({probes: 2, failed: 3}, 50).status, 'No probe data');
assert.equal(widget.probe({probes: 10, failed: 10}, 50).status, 'All probes failed');
assert.equal(widget.probe({probes: 10, failed: 0, delay: 500, probeTime: 0}, 50).status, 'Probes OK');
assert.match(widget.probe({probes: 10, failed: 0, probeTime: 0}, 50).title, /does not provide/);
assert.equal(widget.probe({probes: 10, failed: 10, probeTime: 40, window: 10}, 50).tone, 'danger');
assert.equal(widget.probe({probes: 8, failed: 1, delay: 22, probeTime: 1, window: 200}, 500).status, 'Stale probes');
assert.match(widget.probe({probes: 8, failed: 1, delay: 22, probeTime: 1, window: 200}, 100).detail, /22 ms.*12.5%/);
assert.equal(widget.rate(1250000n, 10), '1 Mbit/s');
assert.equal(widget.rate(0n, 10), '0 bit/s');
assert.equal(widget.rate(null, 10), '—');
assert.equal(widget.total('1024'), '1 KiB');

function tunnelTick(sample, up, down, generation = 't1') {
    row.tunnel = {sample, up, down, generation};
    const next = new Map(), change = widget.tunnelActivity(row, next);
    widget.previous = next;
    return change;
}
row.metrics = 'unavailable without Burst Observatory';
assert.equal(tunnelTick(100, '100', '100'), null);
assert.equal(tunnelTick(110, '1250100', '2500100').up, 1250000n);
assert.equal(tunnelTick(120, '1', '2500100'), null);
assert.equal(tunnelTick(130, '100', '100', 't2'), null);
assert.equal(tunnelTick(140, '100', '100', 't2').down, 0n);
assert.equal(tunnelTick(200, '100', '100', 't2'), null);

async function lifecycle() {
    const messages = [];
    widget.panel = {text: msg => messages.push(msg)};
    const first = widget.onWidgetTick();
    timeout();
    assert(requests[0].signal.aborted);
    await widget.onWidgetTick();
    assert.equal(requests.length, 1);
    const late = {ok: true, json: async () => ({time: 10, instances: []})};
    requests[0].resolve(late);
    await first;
    assert.match(messages[0], /stale/);
    const second = widget.onWidgetTick();
    widget.onVisibilityChanged(false);
    assert(requests[1].signal.aborted);
    requests[1].resolve(late);
    await second;
    await widget.onWidgetTick();
    assert.equal(requests.length, 2);
    widget.onVisibilityChanged(true);
    const third = widget.onWidgetTick();
    widget.onWidgetClose();
    assert(requests[2].signal.aborted);
    requests[2].resolve(late);
    await third;
    await widget.onWidgetTick();
    assert.equal(requests.length, 3);
    assert.equal(messages.length, 2);
}
async function mount(id) {
    const instance = new Widget();
    instance.setId(id);
    const detached = instance.getMarkup();
    const html = detached.prop('outerHTML');
    const [, key, text] = html.match(/^<div id="([^"]*)">(.*)<\/div>$/);
    const visible = new Element().attr('id', key).text(text);
    mounted.set(key, visible);
    await instance.onMarkupRendered();
    return {instance, visible, detached};
}

async function rendering() {
    const a = await mount('xray:1');
    assert.match(a.detached.markup, /height:390px.*overflow-y:auto.*scrollbar-gutter:stable/);
    const lab = {time: 1798419707, instances: [{
        id: '3dd6659c-ceaa-47df-8db7-9cbf1af2f359', name: 'Example ins',
        enabled: true, core: true, tun: true, metrics: 'unavailable without Burst Observatory',
        confirmed: false, source: null, configured: 'Example-Subscription default Example-Node-2', balance: null,
        tunnel: {generation: 't1', sample: 1798419707, up: '100', down: '100'},
        nodes: [{id: 'node', name: 'Example-Node-2', member: false, fallback: false,
            up: null, down: null, probes: null, failed: null, delay: null, probeTime: null, window: null}]
    }]};
    async function refresh(target, data) {
        const tick = target.instance.onWidgetTick();
        requests.at(-1).resolve({ok: !!data, json: async () => data});
        await tick;
    }
    await refresh(a, lab);
    const id = lab.instances[0].id;
    const view = a.instance.views.get(id);
    assert.match(view.overview.content, /Example ins.*Xray running.*TUN running.*Settings unverified.*Example-Node-2.*TUN traffic.*—.*—/);
    assert.match(view.overview.content, /unavailable without Burst Observatory/);
    assert.match(view.body.content, /Configured \(not verified as applied\).*Example-Subscription default Example-Node-2/);
    assert.equal(view.details.prop('open'), false);
    view.details.prop('open', true);
    lab.time += 10;
    lab.instances[0].tunnel = {generation: 't1', sample: lab.time, up: '1250100', down: '2500100'};
    await refresh(a, lab);
    assert.equal(a.instance.views.get(id).details, view.details);
    assert.equal(view.details.prop('open'), true);
    assert.match(view.overview.content, /1 Mbit\/s.*2 Mbit\/s/);
    lab.time += 10;
    lab.instances[0].tunnel.sample = lab.time;
    lab.instances[0].balance = 'proxy-balance / leastLoad';
    lab.instances[0].metrics = 'live';
    lab.instances[0].generation = 'core2';
    lab.instances[0].sample = lab.time;
    lab.instances[0].nodes = [{id: 'a', name: 'A', member: true, fallback: true, up: '0', down: '0',
        probes: 10, failed: 1, delay: 22, probeTime: lab.time, window: 100}];
    lab.instances[0].selection = {mode: 'preferred', nodes: ['a'], states: {a: 'preferred'}};
    await refresh(a, lab);
    assert.match(view.body.content, /A Member Fallback Preferred Probe failures/);
    assert.match(view.overview.content, /Estimated preferred pool A/);
    assert.doesNotMatch(view.body.content, /Freshness unknown/);
    a.visible.scrollTop(180);
    lab.time += 10;
    lab.instances[0].sample = lab.time;
    lab.instances[0].tunnel.sample = lab.time;
    lab.instances[0].nodes[0].up = '1250000';
    await refresh(a, lab);
    assert.match(view.body.content, /Bytes changed.*Outbound traffic.*1 Mbit\/s.*0 bit\/s/);
    assert.doesNotMatch(view.overview.content, /Observed outbound activity|Bytes changed/);
    assert.equal(a.visible.scrollTop(), 180);
    lab.instances[0].selection = {mode: 'fallback', nodes: ['a'], states: {a: 'fallback'}};
    await refresh(a, lab);
    assert.match(view.overview.content, /Estimated fallback route A/);
    assert.match(view.body.content, /Estimated fallback/);
    view.details.prop('open', false);
    await refresh(a, lab);
    assert.equal(view.details.prop('open'), false);
    view.details.prop('open', true);
    await refresh(a, null);
    assert.match(a.visible.content, /unavailable.*stale/);
    await refresh(a, lab);
    assert.equal(a.instance.views.get(id).details.prop('open'), true);
    const reloaded = await mount('xray:1');
    await refresh(reloaded, lab);
    assert.equal(reloaded.instance.views.get(id).details.prop('open'), true);
    assert.equal(a.detached.content, 'Loading Xray…');
    const b = await mount('xray[2]');
    assert.notEqual(a.visible.id, b.visible.id);
    await refresh(b, {time: 10, instances: []});
    assert.equal(b.visible.content, 'No Xray instances configured');
    await refresh(b, null);
    assert.match(b.visible.content, /unavailable.*stale/);
    assert.match(a.visible.content, /Example ins/);
    assert.equal(b.detached.content, 'Loading Xray…');
    mounted.delete(b.visible.id);
    await assert.rejects(async () => b.instance.onMarkupRendered(), /not mounted/);
}
lifecycle().then(rendering).then(() => console.log('Dashboard fixtures passed')).catch(e => {
    console.error(e);
    process.exitCode = 1;
});
