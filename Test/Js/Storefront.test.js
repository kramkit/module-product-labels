'use strict';

const {readFileSync} = require('node:fs');
const {join} = require('node:path');
const vm = require('node:vm');
const assert = require('node:assert/strict');
const test = require('node:test');
const {
    variantOption, requestPlan, matchingPlacements, validityMs, safeUrl, foregroundColor
} = require('../../view/frontend/web/js/labels.js');

test('only the exact full Hyvä selection can request a child', () => {
    const attributes = ['15', '23'];
    assert.deepEqual(variantOption({productIndex: '12', selectedValues: {15: '90'}}, attributes), {
        selected: 0, partial: true
    });
    assert.deepEqual(variantOption({productIndex: '12', selectedValues: {15: '90', 23: '11'}}, attributes), {
        selected: 12, partial: false
    });
    assert.deepEqual(variantOption({productIndex: null, selectedValues: {15: '90', 23: '11'}}, attributes), {
        selected: 0, partial: true
    });
    assert.deepEqual(variantOption({productIndex: '12', selectedValues: {15: '90', 27: '11'}}, attributes), {
        selected: 0, partial: true
    });
    assert.deepEqual(variantOption({productIndex: 0, selectedValues: []}, attributes), {
        selected: 0, partial: false
    });
});

test('batch groups duplicate placements but preserves surface and child', () => {
    const list = {surface: 'list', product: 9, version: 1, selected: 11};
    const placement = {...list};
    const related = {...list, surface: 'related'};
    const alternate = {...list, selected: 12};
    const partial = {...list, selected: 0, partial: true};
    const quote = {surface: 'cart', item: 7, selected: 12, product: 9};
    const plan = requestPlan([list, placement, related, alternate, partial, quote]);

    assert.deepEqual([...plan.keys()], ['list/9/11', 'related/9/11', 'list/9/12', 'cart/7']);
    assert.deepEqual(plan.get('list/9/11').placements.map(value => value.state), [list, placement]);
    assert.deepEqual(plan.get('cart/7').request, {surface: 'cart', item: 7});
});

test('late replies cannot resurrect an old variant or a removed placement', () => {
    const state = {surface: 'product', product: 9, version: 1, selected: 11, marker: {isConnected: true}};
    const entry = requestPlan([state]).get('product/9/11');
    const row = {...entry.request};
    assert.equal(matchingPlacements(entry, row).length, 1);
    assert.equal(matchingPlacements(entry, {...row, selected: 12}).length, 0);
    state.marker.isConnected = false;
    assert.equal(matchingPlacements(entry, row).length, 0);
    state.marker.isConnected = true;
    state.version += 1;
    assert.equal(matchingPlacements(entry, row).length, 0);
});

test('hard expiry uses the origin clock and accounts for complete transport time', () => {
    assert.equal(validityMs(10, 0, 500), Infinity);
    assert.equal(validityMs(10.5, 12, 250), 1250);
    assert.equal(validityMs(11.875, 12, 126), 0);
    assert.equal(validityMs(13, 12, 0), 0);
});

test('shopper links and artwork accept only allowed schemes', () => {
    const base = 'https://shop.example/product';
    assert.equal(safeUrl('/offers?code=tea', base), 'https://shop.example/offers?code=tea');
    assert.equal(safeUrl('https://docs.example/terms', base), 'https://docs.example/terms');
    assert.equal(safeUrl('http://shop.example/media/a.png', base, true), '');
    assert.equal(safeUrl('http://shop.example/media/a.png', 'http://shop.example', true),
        'http://shop.example/media/a.png');
    for (const denied of ['//elsewhere.example', '/%2ffoo', '/%5chost', 'javascript:alert(1)',
        'https://name@docs.example', 'https:\\docs.example', 'https://docs.example/path x']) {
        assert.equal(safeUrl(denied, base), '');
    }
});

test('low contrast merchant colors retain the background with readable text', () => {
    assert.equal(foregroundColor('#006347', '#ffffff'), '#ffffff');
    assert.equal(foregroundColor('#fafafa', '#ffffff'), '#000000');
    assert.equal(foregroundColor('#101010', '#010101'), '#ffffff');
});

function loadMixin(name) {
    let methods;
    const jquery = {
        mage: {},
        widget: (path, original, definition) => { methods = definition; }
    };
    const context = {
        define: (dependencies, factory) => factory(jquery)({}),
        CustomEvent: class {
            constructor(type, options) {
                this.type = type;
                this.detail = options.detail;
            }
        }
    };
    vm.runInNewContext(readFileSync(join(__dirname, '../../view/frontend/web/js', name), 'utf8'), context);
    return methods;
}

test('Luma dropdown reports an exact combination after Magento updates the controls', () => {
    const mixin = loadMixin('configurable-mixin.js');
    let selection;
    const settings = [{config: {id: 15}, value: '90'}, {config: {id: 23}, value: '11'}];
    const widget = {
        options: {settings, spConfig: {productId: 9, index: {12: {15: '90', 23: '11'}}}},
        _super() {},
        element: [{dispatchEvent: event => { selection = event.detail; }}]
    };
    mixin._configureElement.call(widget, settings[1]);
    assert.equal(selection.selected, '12');
    settings[1].value = 'invalid';
    mixin._configureElement.call(widget, settings[1]);
    assert.equal(selection.selected, 0);
    assert.equal(selection.partial, true);
});

test('Luma swatches with one candidate still require every option', () => {
    const mixin = loadMixin('swatch-mixin.js');
    let selection;
    let chosenOptions = 1;
    const root = [{dispatchEvent: event => { selection = event.detail; }}];
    root.find = () => ({length: chosenOptions});
    const widget = {
        options: {jsonConfig: {productId: 9, attributes: [{}, {}]}, classes: {attributeClass: 'swatch-attribute'}},
        _super() {},
        getProductId: () => 11,
        element: root
    };
    mixin._Rebuild.call(widget);
    assert.equal(selection.selected, 0);
    assert.equal(selection.partial, true);
    chosenOptions = 2;
    mixin._Rebuild.call(widget);
    assert.equal(selection.selected, 11);
    assert.equal(selection.partial, false);
});

test('a variant switch preserves one empty price line without retaining the old offer', () => {
    const {reserveVariantPrice} = require('../../view/frontend/web/js/labels.js');
    for (const height of [0, 32, 180]) {
        let inserted;
        const slot = {
            offsetHeight: height, isConnected: true, textContent: 'Old claim',
            ownerDocument: {
                createElement(tag) {
                    return {tag, style: {}, setAttribute(name, value) { this[name] = value; }};
                }
            },
            replaceWith(element) { inserted = element; }
        };
        const state = {configurable: true, surface: 'product', priceSlot: slot};
        reserveVariantPrice({...state, surface: 'list'});
        reserveVariantPrice({...state, configurable: false});
        reserveVariantPrice({...state, priceSlot: {...slot, isConnected: false}});
        assert.equal(inserted, undefined);
        reserveVariantPrice(state);
        if (!height) {
            assert.equal(inserted, undefined);
            continue;
        }
        assert.equal(inserted, state.priceReserve);
        assert.equal(inserted.tag, 'div');
        assert.equal(inserted['aria-hidden'], 'true');
        assert.equal(inserted.textContent, undefined);
        assert.equal(inserted.style.blockSize, height === 32 ? '32px' : '44px');
    }
});

test('the product label and study use the visible title at each breakpoint', () => {
    const {productTitle} = require('../../view/frontend/web/js/labels.js');
    const mobile = {width: 1, height: 1};
    const desktop = {width: 340, height: 45};
    const h1 = {getBoundingClientRect: () => mobile};
    const title = {getBoundingClientRect: () => desktop};
    const doc = {
        defaultView: {getComputedStyle: () => ({visibility: 'visible'})},
        querySelector: selector => selector.startsWith('h1') ? h1 : title
    };
    assert.equal(productTitle(doc), title);
    desktop.width = 0;
    assert.equal(productTitle(doc), null);
    mobile.width = 264;
    mobile.height = 54;
    assert.equal(productTitle(doc), h1);
});

test('a selection hint skips only the first empty product lookup', () => {
    const marker = {dataset: {kramkitAwaitSelection: '1'}};
    const state = {surface: 'product', product: 9, configurable: true, selected: 0, marker};
    assert.equal(requestPlan([state], true).size, 0);
    assert.ok(requestPlan([state], false).has('product/9/0'));
    assert.ok(requestPlan([{...state, selected: 21}], true).has('product/9/21'));
    assert.ok(requestPlan([{...state, configurable: false}], true).has('product/9/0'));
    assert.ok(requestPlan([{...state, surface: 'list'}], true).has('list/9/0'));
    assert.ok(requestPlan([state, {surface: 'minicart', item: 4}], true).has('minicart/4'));
});

test('idle configuration leaves JSON unread and partial controls skip the index', () => {
    const {readVariant, variantConfig} = require('../../view/frontend/web/js/labels.js');
    let reads = 0;
    const controls = [{dataset: {attributeId: '15'}, value: ''}, {dataset: {attributeId: '23'}, value: ''}];
    const script = {
        parentElement: {querySelectorAll: () => controls},
        get textContent() {
            reads++;
            return '{"attributes":{"15":{},"23":{}},"index":{}}';
        }
    };
    assert.deepEqual(readVariant(script), {selected: 0, partial: false});
    assert.equal(reads, 0);
    controls[0].value = '91';
    const cached = variantConfig(script);
    cached.index = new Proxy({}, {ownKeys() { throw new Error('Partial selection touched index'); }});
    assert.deepEqual(readVariant(script), {selected: 0, partial: true});
    assert.equal(variantConfig(script), cached);
});

test('large exact selections reuse the last match and invalidate when product data changes', () => {
    const {readVariant, variantConfig} = require('../../view/frontend/web/js/labels.js');
    const controls = [{dataset: {attributeId: '15'}, value: '5000'}, {dataset: {attributeId: '23'}, value: '11'}];
    const attributes = {15: {}, 23: {}};
    const index = Object.fromEntries(Array.from({length: 5000}, (_, i) => [i + 10, {15: i + 1, 23: 11}]));
    const script = {parentElement: {querySelectorAll: () => controls}, textContent: JSON.stringify({attributes, index})};
    const config = variantConfig(script);
    let scans = 0;
    config.index = new Proxy(config.index, {ownKeys(target) { scans++; return Reflect.ownKeys(target); }});
    assert.equal(readVariant(script).selected, 5009);
    assert.equal(readVariant(script).selected, 5009);
    assert.equal(scans, 1);
    controls[1].value = '12';
    assert.deepEqual(readVariant(script), {selected: 0, partial: true});
    script.textContent = JSON.stringify({attributes, index: {32: {15: 5000, 23: 12}}});
    assert.deepEqual(readVariant(script), {selected: 32, partial: false});
});

test('Hyvä startup is activated once by shopper input, restored options or the fallback timer', () => {
    const plugin = readFileSync(join(__dirname, '../../Plugin/PublicPage.php'), 'utf8');
    const script = plugin.split("<<<'JS'\n")[1].split('\nJS;')[0];
    for (const trigger of ['pointerdown', 'keydown', 'focusin', 'change', 'configurable-selection-changed',
        'toggle-cart', 'restored', 'deep-link', 'timeout']) {
        const handlers = new Map();
        let timer, imports = 0;
        const template = {
            isConnected: true,
            content: {},
            replaceWith(content) {
                assert.equal(content, this.content);
                this.isConnected = false;
                imports++;
            }
        };
        vm.runInNewContext(script, {
            location: {hash: trigger === 'deep-link' ? '#15=23' : ''},
            document: {
                querySelector: selector => selector.startsWith('template') ? template : trigger === 'restored',
                importNode: node => node
            },
            window: {
                addEventListener(name, handler) { handlers.set(name, handler); },
                removeEventListener(name, handler) {
                    assert.equal(handlers.get(name), handler);
                    handlers.delete(name);
                }
            },
            setTimeout(callback, delay) {
                assert.equal(delay, 1200);
                timer = callback;
                return 1;
            },
            clearTimeout(id) { assert.equal(id, 1); }
        });
        assert.equal(handlers.has('load'), false);
        if (trigger !== 'restored' && trigger !== 'deep-link') {
            assert.equal(imports, 0);
            if (trigger === 'timeout') timer();
            else handlers.get(trigger)();
        }
        assert.equal(imports, 1);
        timer();
        assert.equal(imports, 1);
        assert.equal(handlers.has('change'), false);
    }
});

test('late Hyvä swatch initialization keeps duplicate cards on their own variants', async () => {
    const {listingSelection} = require('../../view/frontend/web/js/labels.js');
    const card = value => ({
        configurable: true, product: 17, marker: {isConnected: true}, card: {}, version: 0,
        config: {
            parentElement: {querySelectorAll: () => [{dataset: {attributeId: '15'}, value}]},
            textContent: JSON.stringify({attributes: {15: {}}, index: {23: {15: 1}, 24: {15: 2}}})
        }
    });
    const first = card(1), second = card(2);
    const apply = (state, selection) => { state.selected = selection.selected; state.version++; };
    const change = (productIndex, source) => listingSelection([first, second], {
        productId: '17', productIndex, selectedValues: {15: productIndex - 22}
    }, source, state => state.config, apply);
    change(24, null);
    await new Promise(resolve => setTimeout(resolve, 5));
    assert.deepEqual([first.selected, second.selected], [23, 24]);
    change(23, null);
    change(24, first.card);
    assert.equal(first.selected, 24);
    second.marker.isConnected = false;
    await new Promise(resolve => setTimeout(resolve, 5));
    assert.deepEqual([first.version, second.version], [2, 1]);
    assert.equal(first.selected, 24);
});

test('responsive titles move the name slot without rebuilding the price or losing focus', () => {
    const {moveTitleSlots} = require('../../view/frontend/web/js/labels.js');
    const moved = [];
    let focus = 0;
    const activeElement = {focus: options => { assert.ok(options.preventScroll); focus++; }};
    const name = {
        hasAttribute: attr => attr === 'data-kramkit-name', isConnected: true,
        contains: node => node === activeElement
    };
    const price = {hasAttribute: () => false, isConnected: true};
    const states = [{surface: 'product', slots: [name, price]}, {surface: 'list', slots: [name]}];
    const title = {parentNode: {}, nextSibling: price, after: node => moved.push(node)};
    moveTitleSlots(states, title, {activeElement});
    assert.deepEqual(moved, [name]);
    assert.equal(focus, 1);
    title.parentNode.moveBefore = (node, next) => { assert.equal(next, price); moved.push(node); };
    moveTitleSlots(states, title, {activeElement});
    assert.deepEqual(moved, [name, name]);
    assert.equal(focus, 1);
});

test('a configurable product announces verified selections once and clears the previous label', () => {
    const {announceSelection} = require('../../view/frontend/web/js/labels.js');
    const changes = [];
    const state = {status: {set textContent(text) { changes.push(text); }}, announce: true};
    const visible = [{text: 'Verified 30% off'}, {text: 'Ships tomorrow'}];
    const removed = 'Previous product label removed.';
    announceSelection(state, visible, removed);
    announceSelection(state, visible, removed);
    assert.deepEqual(changes, ['Verified 30% off · Ships tomorrow']);
    Object.assign(state, {announce: true, hadLabel: true});
    announceSelection(state, [], removed);
    announceSelection(state, [], removed);
    assert.deepEqual(changes, ['Verified 30% off · Ships tomorrow', removed]);
    const hidden = {status: {textContent: ''}, announce: true};
    announceSelection(hidden, [], removed);
    assert.equal(hidden.status.textContent, '');
    assert.doesNotThrow(() => announceSelection({}, visible, removed));
});

test('a rapid partial and complete selection keeps the removal notice without repeating it', () => {
    const {announceSelection, clearClaim} = require('../../view/frontend/web/js/labels.js');
    const state = {status: {textContent: 'Verified 30% off'}, hadLabel: true, announce: true};
    clearClaim(state);
    assert.equal(state.status.textContent, '');
    announceSelection(state, [], 'Removed');
    assert.equal(state.status.textContent, 'Removed');
    state.announce = true;
    clearClaim(state);
    assert.equal(state.status.textContent, 'Removed');
    announceSelection(state, [], 'Removed');
    assert.equal(state.status.textContent, 'Removed');
    announceSelection(state, [{text: 'New offer'}], 'Removed');
    assert.equal(state.status.textContent, '');
});
