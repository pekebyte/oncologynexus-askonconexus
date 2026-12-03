import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

const code = readFileSync(new URL('../assets/admin.js', import.meta.url), 'utf8');
const settle = () => new Promise((resolve) => setImmediate(resolve));

function dashboard(fetch) {
    const listeners = {};
    const timers = new Map();
    const result = {};
    const previousError = { hidden: false };
    const card = { querySelector: (selector) => selector === '[data-onx-result]' ? result : previousError };
    const button = {
        disabled: false,
        getAttribute: () => 'trends',
        closest: () => card,
    };
    const context = {
        AbortController, fetch,
        window: {
            OnxAskAdmin: { restUrl: 'https://site.test/wp-json/oncologynexus/v1/', nonce: 'test-nonce' },
            setTimeout(callback, delay) { timers.set(1, { callback, delay }); return 1; },
            clearTimeout: (id) => timers.delete(id),
        },
        document: { addEventListener(name, callback) { (listeners[name] ||= []).push(callback); } },
    };
    vm.runInNewContext(code, context);
    listeners.click[0]({ target: { closest: () => button }, preventDefault() {} });
    return { result, button, previousError, timers };
}

test('a completed manual refresh displays the number of sourced topics', async () => {
    let calls = 0;
    const d = dashboard(async (url, options) => {
        calls++;
        assert.ok(url.endsWith('/ask/trends/refresh'));
        assert.equal(options.method, 'POST');
        assert.equal(options.credentials, 'same-origin');
        return Response.json({ status: 'ready', items: [{ id: 'real-topic' }] });
    });
    assert.equal(d.button.disabled, true);
    await settle();
    assert.equal(d.result.textContent, 'Updated: 1 sourced trend(s).');
    assert.equal(d.button.disabled, false);
    assert.equal(d.previousError.hidden, true);
    assert.equal(d.timers.size, 0);
    assert.equal(calls, 1);
});

test('a stalled manual refresh ends the busy state without starting another paid request', async () => {
    let calls = 0;
    const d = dashboard((url, options) => {
        calls++;
        return new Promise((resolve, reject) => {
            options.signal.addEventListener('abort', () => reject(new DOMException('Aborted', 'AbortError')));
        });
    });
    const timer = [...d.timers.values()][0];
    assert.equal(timer.delay, 15000);
    timer.callback();
    await settle();
    assert.match(d.result.textContent, /did not respond in time/);
    assert.equal(d.button.disabled, false);
    assert.equal(d.result.className, 'onx-ask-inline-result is-error');
    assert.equal(d.timers.size, 0);
    assert.equal(calls, 1);
});

test('provider failures and invalid responses never display a successful refresh', async () => {
    for (const response of [Response.json({ message: 'Grok failed: quota exceeded' }, { status: 503 }), Response.json({})]) {
        const d = dashboard(async () => response);
        await settle();
        assert.equal(d.result.className, 'onx-ask-inline-result is-error');
        assert.equal(d.previousError.hidden, false);
        assert.equal(d.button.disabled, false);
        assert.equal(d.timers.size, 0);
    }
});

test('a proxy or PHP error exposes the HTTP status instead of Something went wrong', async () => {
    const d = dashboard(async () => new Response('<html>Gateway timeout</html>', { status: 504 }));
    await settle();
    assert.match(d.result.textContent, /HTTP 504 without JSON error details/);
    assert.equal(d.result.className, 'onx-ask-inline-result is-error');
    assert.equal(d.button.disabled, false);
});


test('a queued refresh polls status without starting another refresh', async () => {
    let calls = 0;
    const d = dashboard(async (url, options) => {
        calls++;
        if (calls === 1) {
            assert.equal(options.method, 'POST');
            return Response.json({ status: 'queued' });
        }
        assert.ok(url.endsWith('/ask/trends/refresh/status'));
        assert.equal(options.method, 'GET');
        return Response.json({ status: 'ready', items: [{ id: 'topic' }] });
    });
    await settle();
    assert.equal(d.button.disabled, true);
    const timer = [...d.timers.values()][0];
    assert.equal(timer.delay, 5000);
    d.timers.clear();
    timer.callback();
    await settle();
    assert.equal(d.result.textContent, 'Updated: 1 sourced trend(s).');
    assert.equal(d.button.disabled, false);
    assert.equal(calls, 2);
});
