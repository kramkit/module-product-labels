'use strict';

const {readFileSync} = require('node:fs');
const vm = require('node:vm');
const {join} = require('node:path');
const assert = require('node:assert/strict');
const test = require('node:test');
const {overlaps, clipped, inspect} = require('../../view/frontend/web/js/fit.js');

test('presets only change appearance and provide readable color pairs', () => {
    let library;
    vm.runInNewContext(readFileSync(join(__dirname, '../../view/adminhtml/web/js/studio.js'), 'utf8'), {
        define(_, module) { library = module(x => x).presets; }
    });
    const luminance = color => color.slice(1).match(/../g)
        .map(value => parseInt(value, 16) / 255)
        .map(c => c <= 0.04045 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4)
        .reduce((sum, value, i) => sum + [0.2126, 0.7152, 0.0722][i] * value, 0);
    assert.equal(library.length, 12);
    assert.equal(new Set(library.map(p => JSON.stringify(p.design))).size, 12);
    for (const {design, name} of library) {
        assert.deepEqual(Object.keys(design).sort(), ['border', 'color', 'foreground', 'inset', 'radius', 'scale', 'style']);
        const [a, b] = [design.color, design.foreground].map(luminance).sort((x, y) => y - x);
        assert.ok((a + 0.05) / (b + 0.05) >= 4.5, name);
    }
});

test('geometry tolerates rounding but reports clipped content and real overlaps', () => {
    const box = {left: 10, right: 100, top: 20, bottom: 50};
    assert.equal(overlaps(box, {...box, left: 99.5}), false);
    assert.equal(overlaps(box, {...box, top: 48}), true);
    assert.equal(clipped(box, {...box, left: 12}), true);
    assert.equal(clipped(box, {...box, left: 12}, false, true), false);
});

test('fit checks do not treat an inaccessible card as a pass', () => {
    assert.deepEqual(inspect({querySelector: () => null, querySelectorAll: () => []}, {kind: 'category'}), ['missing']);
});

test('price, purchase control and link obstruction are distinguished from a safe overlay', () => {
    const bounds = {left: 5, right: 80, top: 20, bottom: 50, width: 75, height: 30};
    const blocked = {getClientRects: () => [bounds], getBoundingClientRect: () => bounds, closest: () => null};
    const image = {...blocked, closest: selector => selector === 'a' ? image : null};
    const doc = {
        defaultView: {innerWidth: 390, getComputedStyle: () => ({overflowX: 'visible', overflowY: 'visible'})},
        documentElement: {scrollWidth: 390},
        elementFromPoint: () => image,
        querySelectorAll: selector => selector === 'a img' ? [image] : [{...blocked}]
    };
    assert.deepEqual(inspect(doc, {kind: 'product'}), ['price', 'button']);
    doc.elementFromPoint = () => blocked;
    assert.deepEqual(inspect(doc, {kind: 'product'}), ['price', 'button', 'image']);
});
