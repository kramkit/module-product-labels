'use strict';

const {readFileSync} = require('node:fs');
const {join} = require('node:path');
const vm = require('node:vm');
const test = require('node:test');
const assert = require('node:assert/strict');

async function check({nested, missingStyle, missingScript, store = 'en'}) {
    let initialize, run;
    const requests = [];
    const evidence = {};
    const row = {dataset: {kkSurface: 'product'}, querySelector: () => evidence};
    const link = {href: 'https://shop.example.com/item', closest: () => row};
    const button = {addEventListener(event, listener) { run = listener; }};
    const root = {
        querySelector: selector => ({
            '[data-kk-checks]': {dataset: {enabled: '1', product: '17', store: 'en'}},
            '[data-kk-checks-status]': {},
            '[data-kk-run-checks]': button
        })[selector],
        querySelectorAll: () => [link]
    };
    function asset(selector) {
        if (selector.startsWith('script[')) {
            return missingScript ? null : {getAttribute: () => '/static/KramKit_ProductLabels/js/labels.js'};
        }
        if (selector === '[data-kramkit-store-code]') return {dataset: {kramkitStoreCode: store}};
        if (selector.startsWith('style[') && !missingStyle) return {textContent: '.kpl-badge{}'};
        return null;
    }
    const page = {
        querySelector(selector) {
            if (selector === 'template[data-kramkit-gallery]') {
                return nested ? {content: {querySelector: asset}} : null;
            }
            if (selector === '[data-kramkit-label-endpoint]' || /^(h1|\.product-info|#gallery)/.test(selector)) return {};
            return nested ? null : asset(selector);
        },
        querySelectorAll: () => [{
            dataset: {kramkitLabelSurface: 'product', kramkitLabelProduct: '17'},
            closest: () => null, hasAttribute: () => false
        }]
    };
    vm.runInNewContext(readFileSync(join(__dirname, '../../view/adminhtml/web/js/readiness.js'), 'utf8'), {
        setTimeout, clearTimeout, AbortController, URL,
        document: {createElement: () => ({content: page})},
        define: (imports, factory) => { initialize = factory(message => message); },
        fetch: async (url, options) => {
            requests.push([String(url), options.method || 'GET', options.credentials]);
            return {ok: true, headers: {get: () => 'text/html'}, text: async () => ''};
        }
    });
    initialize({}, root);
    await run();
    return {requests, text: evidence.textContent};
}

test('readiness validates normal and inert Hyvä assets without executing the page', async () => {
    for (const nested of [true, false]) {
        const result = await check({nested});
        assert.equal(result.text, '1 placement markers found for the renderer.');
        assert.deepEqual(result.requests, [
            ['https://shop.example.com/item', 'GET', 'omit'],
            ['https://shop.example.com/static/KramKit_ProductLabels/js/labels.js', 'HEAD', 'omit']
        ]);
    }
});

test('an inert fragment cannot mask a wrong store or missing runtime or styles', async () => {
    assert.match((await check({nested: true, store: 'de'})).text, /store view de/);
    assert.match((await check({nested: true, missingStyle: true})).text, /stylesheet is missing/);
    assert.match((await check({nested: true, missingScript: true})).text, /renderer or batch endpoint is missing/);
});
