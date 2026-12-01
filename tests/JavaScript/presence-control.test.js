import assert from 'node:assert/strict';
import {afterEach, beforeEach, test} from 'node:test';
import presenceControl from '../../resources/js/presence-control.js';

let control;
let calls;
let initial;

beforeEach(() => {
    calls = [];
    initial = {session_id: 7, slot_id: 3, open: true, owned: true, state: 'available',
        can_reconnect: false, heartbeat_seconds: 20, available: '28 min', extra: '8 min', login_prompt: false};
    Object.defineProperty(globalThis, 'navigator', {value: {onLine: true}, configurable: true});
    const storage = new Map();
    globalThis.sessionStorage = {getItem: key => storage.get(key), setItem: (key, value) => storage.set(key, value), removeItem: key => storage.delete(key)};
    globalThis.window = new EventTarget();
    globalThis.document = Object.assign(new EventTarget(), {hidden: false, querySelector: () => ({content: 'artificial-csrf'})});
    globalThis.fetch = async (url, options) => {
        calls.push({url, action: options.body ? JSON.parse(options.body).action : null});
        return {ok: true, status: 200, json: async () => ({...initial})};
    };
});

afterEach(() => control?.destroy());

function mount(state = initial) {
    control = presenceControl({...state}, '/presence', '/presence/update');
    control.$nextTick = fn => fn();
    control.$refs = {loginPrompt: {open: false, close() {this.open = false;}, showModal() {this.open = true;}}};
    control.init();
    return control;
}

const settled = () => new Promise(resolve => setImmediate(resolve));

test('a short offline period resumes automatically and retains the accumulated totals', async () => {
    mount();
    navigator.onLine = false;
    window.dispatchEvent(new Event('offline'));
    assert.equal(control.connected, false);
    assert.equal(control.reconnectPending, true);
    await control.refresh();
    assert.equal(calls.length, 0);
    navigator.onLine = true;
    window.dispatchEvent(new Event('online'));
    await settled();
    assert.equal(calls[0].action, 'reconnect');
    assert.equal(control.state.available, '28 min');
    assert.equal(control.state.extra, '8 min');
    assert.equal(control.connected, true);
    assert.equal(control.reconnectPending, false);
});

test('a page reopened after the server timeout recovers immediately without asking for a new check-in', async () => {
    mount({...initial, open: false, state: 'disconnected', can_reconnect: true});
    await settled();
    assert.equal(calls[0].action, 'reconnect');
    assert.equal(control.$refs.loginPrompt.open, false);
});

test('a failed request triggers recovery even if the operating system still reports online', async () => {
    mount();
    const success = globalThis.fetch;
    globalThis.fetch = async () => {throw new TypeError('Network unavailable');};
    await control.refresh();
    assert.equal(control.reconnectPending, true);
    globalThis.fetch = success;
    await control.refresh();
    assert.equal(calls[0].action, 'reconnect');
});

test('a short outage is retained across a page reload and cleared after a successful recovery', async () => {
    mount();
    window.dispatchEvent(new Event('offline'));
    control.destroy();
    mount();
    await settled();
    assert.equal(calls[0].action, 'reconnect');
    assert.equal(sessionStorage.getItem('presence-reconnect:7'), undefined);
});

test('an online event arriving during an aborted request retries recovery as soon as the request ends', async () => {
    mount();
    const success = globalThis.fetch;
    globalThis.fetch = async (url, options) => new Promise((resolve, reject) => {
        options.signal.addEventListener('abort', () => reject(new DOMException('Aborted', 'AbortError')), {once: true});
    });
    const pending = control.refresh();
    navigator.onLine = false;
    window.dispatchEvent(new Event('offline'));
    navigator.onLine = true;
    globalThis.fetch = success;
    window.dispatchEvent(new Event('online'));
    await pending;
    await settled();
    assert.equal(calls[0].action, 'reconnect');
    assert.equal(control.connected, true);
});

test('closed, deleted and differently owned presences are never automatically restarted', async () => {
    for (const state of [{...initial, open: false}, {...initial, session_id: null, open: false}, {...initial, owned: false}]) {
        mount(state);
        await control.refresh();
        assert.equal(calls.at(-1).action, null);
        control.destroy();
    }
});

test('a response received after page navigation cannot overwrite or restart the destroyed component', async () => {
    mount();
    let respond;
    globalThis.fetch = async () => new Promise(resolve => {respond = resolve;});
    const pending = control.refresh();
    control.destroy();
    respond({ok: true, status: 200, json: async () => ({...initial, available: '999 min'})});
    await pending;
    assert.equal(control.state.available, '28 min');
    assert.equal(control.timer?._destroyed, true);
});

test('expired authentication stops automatic recovery', async () => {
    mount();
    globalThis.fetch = async () => ({ok: false, status: 419});
    await control.refresh();
    assert.equal(control.stopped, true);
    await control.refresh();
    assert.equal(control.connected, false);
});
