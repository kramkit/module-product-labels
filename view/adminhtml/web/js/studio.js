define(['mage/translate'], function ($t) {
    'use strict';

    const keys = ['style', 'color', 'foreground', 'scale', 'border', 'radius', 'inset'];
    const looks = [
        [$t('Evergreen'), 'pill', '#10583d', '#ffffff', 100, 0, 24, 6],
        [$t('Ink stamp'), 'outline', '#faf9f5', '#262829', 95, 2, 2, 6],
        [$t('Tangerine'), 'round', '#ffb359', '#382008', 110, 0, 18, 8],
        [$t('Blue hour'), 'ribbon', '#193c77', '#f3f8ff', 100, -1, -1, 4],
        [$t('Claret'), 'rectangle', '#852040', '#fff5f8', 105, 0, 3, 6],
        [$t('Mineral'), 'compact', '#daefec', '#124944', 93, 1, 4, 2],
        [$t('Ultraviolet'), 'pill', '#5736a2', '#ffffff', 110, 2, 12, 6],
        [$t('Lemon zest'), 'rectangle', '#f3ec72', '#302f12', 100, 0, 0, 5],
        [$t('Glacier'), 'outline', '#eef6ff', '#14578d', 100, 1, 24, 4],
        [$t('Rosewood'), 'ribbon', '#ffe3db', '#702420', 95, -1, 4, 8],
        [$t('Graphite'), 'compact', '#252834', '#fafbff', 96, 0, 0, 2],
        [$t('Olive grove'), 'round', '#e8ecd8', '#36431c', 100, 1, 10, 6]
    ].map(([name, ...values]) => ({name, design: Object.fromEntries(keys.map((key, i) => [key, String(values[i])]))}));

    function paint(node, design) {
        node.dataset.style = design.style;
        node.style.backgroundColor = /^#[a-f0-9]{6}$/i.test(design.color) ? design.color : '';
        node.style.color = /^#[a-f0-9]{6}$/i.test(design.foreground) ? design.foreground : '';
        node.style.borderWidth = Number(design.border) >= 0 ? Number(design.border) + 'px' : '';
        node.style.borderRadius = Number(design.radius) >= 0 ? Number(design.radius) + 'px' : '';
        node.style.fontSize = Math.min(21, Math.max(13, 0.14 * Number(design.scale))) + 'px';
    }

    function element(name, value, className) {
        const node = document.createElement(name);
        node.textContent = value;
        if (className) {
            node.className = className;
        }
        return node;
    }

    function palette(root, form, field, apply) {
        const find = key => root.querySelector('[data-palette-' + key + ']');
        const slot = find('slot');
        const store = find('store');
        const name = find('name');
        const history = find('history');
        const status = find('status');
        const controls = [store, slot, find('refresh'), name];
        let versions = [];
        for (let i = 1; i <= 6; i++) {
            slot.add(new Option($t('Pair %1').replace('%1', i), String(i)));
        }
        async function sync(save) {
            controls.forEach(control => { control.disabled = true; });
            find('apply').disabled = find('save').disabled = history.disabled = true;
            status.textContent = save ? $t('Saving colors…') : $t('Loading colors…');
            const body = new URLSearchParams({
                form_key: form.elements.namedItem('form_key').value, operation: save ? 'save' : 'read',
                store: store.value, slot: slot.value, name: name.value, revision: versions[0]?.revision || 0,
                color: field('color').value, foreground: field('foreground').value
            });
            try {
                const response = await fetch(root.dataset.url, {
                    method: 'POST', credentials: 'same-origin', cache: 'no-store',
                    headers: {'X-Requested-With': 'XMLHttpRequest'}, body
                });
                const data = await response.json();
                if (!response.ok || !Array.isArray(data.versions)) {
                    status.textContent = data.error || $t('Reload the palette and try again.');
                    find('save').disabled = !save;
                    return;
                }
                versions = data.versions;
                name.value = versions[0]?.name || '';
                history.replaceChildren();
                versions.forEach((v, i) => history.add(new Option(
                    'v' + v.revision + ' · ' + v.name + ' · ' + v.color + ' / ' + v.foreground, String(i)
                )));
                find('save').disabled = false;
                find('apply').disabled = history.disabled = !versions.length;
                status.textContent = save ? $t('Palette saved. Existing campaigns are unchanged.')
                    : (versions.length ? $t('Choose a version to copy both colors.') : $t('This pair is available.'));
            } catch {
                status.textContent = $t('Check your session and reload the palette.');
            } finally {
                controls.forEach(control => { control.disabled = false; });
            }
        }
        find('apply').addEventListener('click', () => {
            const pair = versions[Number(history.value)];
            if (pair) {
                apply({color: pair.color, foreground: pair.foreground}, pair.name + ' · v' + pair.revision);
            }
        });
        find('save').addEventListener('click', () => sync(true));
        find('refresh').addEventListener('click', () => sync(false));
        [store, slot].forEach(input => input.addEventListener('change', () => sync(false)));
        sync(false);
    }

    function initialize(config, root) {
        const form = root.querySelector('[data-kk-campaign]');
        const panel = form.querySelector('[data-kk-studio]');
        const field = key => form.elements.namedItem('campaign[' + key + ']');
        const read = () => Object.fromEntries(keys.map(key => [key, field(key).value]));
        const stack = [];
        const undo = panel.querySelector('[data-look-undo]');
        const status = panel.querySelector('[data-look-status]');
        let ready = false;
        function apply(values, title, record = true) {
            if (record) {
                stack.push(read());
                if (stack.length > 20) {
                    stack.shift();
                }
            }
            for (const key of keys) {
                if (Object.hasOwn(values, key)) {
                    field(key).value = values[key];
                }
            }
            field('color').dispatchEvent(new Event('input', {bubbles: true}));
            field('color').dispatchEvent(new Event('change', {bubbles: true}));
            undo.disabled = !stack.length;
            status.textContent = title;
        }
        const buttons = [];
        const samples = [];
        function draw() {
            if (!panel.open || !ready) {
                return;
            }
            const design = read();
            const text = field('text').value.trim() || $t('Label');
            const short = field('short_text').value.trim() || text;
            buttons.forEach((button, i) => {
                button.setAttribute('aria-pressed', String(keys.every(k => design[k] === looks[i].design[k])));
            });
            samples.forEach((sample, i) => {
                paint(sample, design);
                sample.textContent = i ? text : short;
            });
            const wraps = samples.some(node => {
                const range = document.createRange();
                range.selectNodeContents(node);
                return range.getClientRects().length > 2 || node.scrollWidth > node.clientWidth + 1;
            });
            panel.querySelector('[data-look-warning]').textContent = wraps
                ? $t('This copy can overflow or take more than two lines. Shorten it or reduce the scale.')
                : $t('Illustrative widths. Use the storefront check to evaluate resolved variables and actual product cards.');
        }
        function open() {
            if (panel.open && !ready) {
                ready = true;
                for (const {name, design} of looks) {
                    const button = element('button', '');
                    button.type = 'button';
                    const badge = element('span', $t('Sample'), 'kk-look');
                    badge.setAttribute('aria-hidden', 'true');
                    paint(badge, design);
                    button.append(badge, element('small', name));
                    button.addEventListener('click', () => apply(design, name));
                    buttons.push(button);
                    panel.querySelector('[data-looks]').append(button);
                }
                for (const width of [148, 276]) {
                    const sample = element('div', '');
                    sample.style.width = width + 'px';
                    const badge = element('span', '', 'kk-look');
                    sample.append(element('small', width + ' px'), badge);
                    samples.push(badge);
                    panel.querySelector('[data-samples]').append(sample);
                }
                const colors = panel.querySelector('[data-palette]');
                if (colors) {
                    palette(colors, form, field, apply);
                }
            }
            draw();
        }
        undo.addEventListener('click', () => {
            if (stack.length) {
                apply(stack.pop(), $t('Previous design restored.'), false);
            }
        });
        panel.addEventListener('toggle', open);
        form.addEventListener('input', draw);
        form.addEventListener('change', draw);
        open();
    }

    initialize.presets = looks;
    return initialize;
});
