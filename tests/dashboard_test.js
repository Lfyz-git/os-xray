const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const code = fs.readFileSync(__dirname + '/../plugin/www/js/widgets/Xray.js', 'utf8');
const requests = [];
let timeout;
const Widget = vm.runInNewContext(code.replace('export default ', '') + '\nXray',
    {
        BaseTableWidget: class { onWidgetClose() {} onVisibilityChanged() {} },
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
    const view = widget.describe(row, time, next);
    widget.previous = next;
    return [view.title, ...view.lines].join('\n');
}
assert.match(tick(100), /applied default Paris.*source Feed[^]*counter Δ unknown/);
assert.match(tick(110), /counter Δ ↑0 ↓0/);
row.nodes[0].down++;
assert.match(tick(120), /bytes changed on Paris/);
row.nodes[0].up = 0;
assert.match(tick(130), /counter Δ unknown/);
row.balance = 'proxy-balance / leastLoad';
row.generation = 'pid2';
row.nodes[0].fallback = true;
row.nodes.push({id: 1, name: 'A', member: true, probes: 10, failed: 10, up: 1, down: 2},
    {id: 2, name: 'B', member: true, probes: 8, failed: 1, delay: 22, probeTime: 1, window: 200, up: 0, down: 0});
assert.match(tick(140), /fallback · Paris.*counter Δ unknown/);
row.nodes.forEach(n => n.up++);
const balanced = tick(150);
assert.match(balanced, /bytes changed on Paris, A, B/);
assert.match(balanced, /selection and fallback activation unknown/);
assert.match(balanced, /member · A · historical, freshness unknown .*10\/10/);
assert.match(balanced, /member · B · last sample .*22 ms/);
assert.match(tick(300), /stale.*counter Δ unknown/);
row.metrics = 'unavailable';
assert.match(tick(310), /metrics unavailable[^]*counter Δ unknown/);
row.core = row.tun = false;
row.metrics = 'stopped';
assert.match(tick(320), /Xray stopped[^]*configured/);
row.core = true;
row.metrics = 'live';
row.nodes[0].member = true;
row.nodes[0].up = '9007199254740993';
assert.match(tick(330), /member \+ fallback · Paris.*Δ unknown/);
row.nodes[0].up = '9007199254740994';
assert.match(tick(340), /fallback · Paris.*Δ ↑1/);
row.nodes[0].up = row.nodes[0].down = null;
assert.match(tick(350), /fallback · Paris.*Δ unknown/);
assert.match(widget.probe({probes: 2, failed: 3}, 50), /unknown/);
row.confirmed = false;
row.source = null;
row.configured = 'new feed';
assert.match(tick(360), /pending or unverified[^]*Applied source unknown. Configured: new feed/);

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
lifecycle().then(() => console.log('Dashboard fixtures passed')).catch(e => {
    console.error(e);
    process.exitCode = 1;
});
