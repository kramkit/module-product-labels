'use strict';

const assert = require('node:assert/strict');
const {readFileSync} = require('node:fs');
const {join} = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const source = readFileSync(join(__dirname, '../../view/adminhtml/web/js/finalization.js'), 'utf8');
const jobId = '1'.repeat(32);
const row = (status, fields = {}) => ({
    job: jobId, operation: 'publish', status, version: 7, result_version: status === 'complete' ? 8 : null,
    checked: 0, contexts: 2, scanned: 0, workload: 200, ...fields
});

function element() {
    const listeners = {};

    return {
        hidden: true, dataset: {}, textContent: '',
        addEventListener(name, listener) { listeners[name] = listener; },
        click() { listeners.click(); },
        focus() { this.focused = true; },
        removeAttribute(name) { delete this[name]; }
    };
}

function editor({version = 7, operation = 'publish'} = {}) {
    const clock = {now: 1};
    const timers = new Map();
    const requests = [];
    let ticket = 'review-ticket';
    let refreshes = 0;
    let initialize;
    let nextTimer = 0;
    const nodes = Object.fromEntries(['title', 'status', 'progress', 'count', 'cancel', 'check', 'refresh', 'meter']
        .map(name => [name, element()]));
    const panel = {...element(), dataset: {url: '/finalization'}};
    panel.querySelector = selector => nodes[selector.replace('[data-kk-finalization-', '').replace(']', '')];
    nodes.progress.querySelector = () => nodes.meter;
    const button = {value: operation, disabled: true};
    const fields = {form_key: 'form-key', id: '4', version: String(version)};
    const form = {
        fields, action: '/transition',
        querySelectorAll: () => [button],
        elements: {namedItem: name => ({value: fields[name]})}
    };
    const window = {
        setTimeout(callback, delay) {
            timers.set(++nextTimer, {callback, at: clock.now + delay});
            return nextTimer;
        },
        clearTimeout(timer) { timers.delete(timer); },
        addEventListener() {}
    };
    const fetch = (url, options) => new Promise((resolve, reject) => {
        options.signal.addEventListener('abort', () => reject(new Error('aborted')));
        requests.push({
            url, fields: Object.fromEntries(options.body),
            respond(payload, status = 200) { resolve({status, ok: status < 400, json: async () => payload}); },
            fail() { reject(new Error('disconnected')); }
        });
    });
    vm.runInNewContext(source, {
        define: (dependencies, factory) => { initialize = factory(message => message); },
        AbortController, fetch, window, Date: {now: () => clock.now},
        FormData: class extends Map {
            constructor(form) { super(Object.entries(form?.fields || {})); }
        }
    });
    const controller = initialize(panel, form, {
        ticket: () => ticket,
        reviewAgain: () => { ticket = ''; },
        refresh: () => { refreshes++; }
    });

    return {
        panel, nodes, button, requests,
        review() { ticket = 'fresh-review-ticket'; controller.sync(); },
        start() { return controller.start(button); },
        get refreshes() { return refreshes; },
        advance(milliseconds) {
            clock.now += milliseconds;
            for (const [id, task] of [...timers]) {
                if (task.at <= clock.now) {
                    timers.delete(id);
                    task.callback();
                }
            }
        }
    };
}

function flush() {
    return new Promise(resolve => setImmediate(resolve));
}

test('queues once, polls verified contexts, and shows completion without navigating', async () => {
    const page = editor();
    assert.equal(page.button.disabled, true);
    assert.deepEqual(page.requests[0].fields, {id: '4', form_key: 'form-key', finalization_action: 'latest'});
    page.requests[0].respond([]);
    await flush();
    assert.equal(page.panel.hidden, true);

    const submitted = page.start();
    await page.start();
    assert.equal(page.requests.length, 2);
    assert.equal(page.requests[1].url, '/transition');
    assert.deepEqual(page.requests[1].fields, {
        id: '4', version: '7', form_key: 'form-key', operation: 'publish',
        review_token: 'review-ticket', finalization_response: 'json'
    });
    assert.doesNotMatch(page.nodes.status.textContent, /published/i);
    page.requests[1].respond(row('queued'), 202);
    await submitted;
    assert.equal(page.button.disabled, true);
    assert.equal(page.nodes.cancel.hidden, false);

    page.advance(5000);
    assert.deepEqual(page.requests[2].fields, {id: '4', form_key: 'form-key', finalization_action: 'status', job: jobId});
    page.requests[2].respond(row('running', {checked: 1, scanned: 136}));
    await flush();
    assert.match(page.nodes.count.textContent, /1 of 2 contexts verified\. 136 of about 200/);
    assert.equal(page.nodes.meter.value, 68);
    page.advance(5000);
    page.requests[3].respond(row('complete'));
    await flush();
    assert.match(page.nodes.status.textContent, /Draft version 7 was published/);
    assert.equal(page.nodes.cancel.hidden, true);
    assert.equal(page.nodes.refresh.hidden, false);
    assert.equal(page.button.disabled, true);
    assert.equal(page.refreshes, 0);
    page.nodes.refresh.click();
    assert.equal(page.refreshes, 1);
});

test('rediscovers an approval after a lost start response and reports cancellation', async () => {
    const page = editor({operation: 'approve'});
    page.requests[0].respond([]);
    await flush();

    const submitted = page.start();
    page.requests[1].fail();
    await submitted;
    assert.match(page.nodes.status.textContent, /Checking whether it was queued/);
    assert.equal(page.requests[2].fields.finalization_action, 'latest');

    page.requests[2].respond(row('running', {operation: 'approve'}));
    await flush();
    assert.equal(page.nodes.cancel.hidden, false);
    assert.equal(page.nodes.title.textContent, 'Approval final check');
    page.nodes.cancel.click();
    assert.equal(page.requests[3].fields.finalization_action, 'cancel');
    page.requests[3].respond(row('cancelled', {operation: 'approve'}));
    await flush();
    assert.match(page.nodes.status.textContent, /cancelled/);
    assert.doesNotMatch(page.nodes.status.textContent, /was approved/);
    assert.equal(page.button.disabled, true);
    page.review();
    assert.equal(page.button.disabled, false);
});

test('reconciles an interrupted submission through a transient failure without enabling another start', async () => {
    const page = editor();
    page.requests[0].respond([]);
    await flush();

    const submitted = page.start();
    page.advance(12000);
    await submitted;
    page.requests[2].fail();
    await flush();
    assert.equal(page.nodes.check.hidden, false);
    assert.equal(page.button.disabled, true);

    page.advance(5000);
    page.requests[3].respond([]);
    await flush();
    assert.equal(page.button.disabled, true);

    page.advance(30000);
    page.requests[4].respond([]);
    await flush();
    assert.match(page.nodes.status.textContent, /No new final check appeared/);
    assert.equal(page.button.disabled, true);
    page.review();
    assert.equal(page.button.disabled, false);
});

test('reopened campaign shows its existing job and stops automatic polling at the deadline', async () => {
    const page = editor();
    page.requests[0].respond(row('running'));
    await flush();
    assert.equal(page.button.disabled, true);

    page.advance(10 * 60 * 1000);
    page.requests[1].respond(row('running'));
    await flush();
    assert.equal(page.nodes.check.hidden, false);
    assert.match(page.nodes.status.textContent, /Automatic status checks stopped/);
    page.advance(60000);
    assert.equal(page.requests.length, 2);

    page.nodes.check.click();
    assert.equal(page.requests[2].fields.finalization_action, 'latest');
    page.requests[2].respond(row('expired'));
    await flush();
    assert.match(page.nodes.status.textContent, /expired/);
    assert.equal(page.button.disabled, true);
});

test('reopened approval receipt permits publication of the newer version after a new review', async () => {
    const page = editor({version: 8});
    page.requests[0].respond(row('complete', {operation: 'approve'}));
    await flush();
    assert.match(page.nodes.status.textContent, /Draft version 7 was approved/);
    assert.equal(page.nodes.refresh.hidden, true);
    page.review();
    assert.equal(page.button.disabled, false);
});

test('late cancellation displays the confirmed result and rejects incomplete success receipts', async () => {
    const page = editor();
    page.requests[0].respond(row('queued'));
    await flush();

    page.advance(5000);
    page.nodes.cancel.click();
    assert.equal(page.requests.length, 2);
    page.requests[1].respond(row('running'));
    await flush();
    assert.equal(page.requests[2].fields.finalization_action, 'cancel');
    page.requests[2].respond(row('complete', {result_version: null}));
    await flush();
    assert.match(page.nodes.status.textContent, /unavailable/);
    assert.equal(page.button.disabled, true);
    page.nodes.check.click();
    page.requests[3].respond(row('complete'));
    await flush();
    assert.match(page.nodes.status.textContent, /was published/);
});
