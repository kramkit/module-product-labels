(function () {
    'use strict';

    const markerSelector = '[data-kramkit-label-product]';
    const cardSelector = '.product-item, [data-container^="product-"], [id="wishlist-items"], td';
    const quoteRowSelector = '[data-block="minicart"] li[data-role="product-item"], #cart-drawer ul > li';
    const quoteSurfaces = ['cart', 'minicart', 'checkout'];
    const surfaceTypes = ['list', 'product', 'widget', 'related', 'upsell', 'crosssell', 'wishlist', 'compare'];
    const styles = ['pill', 'rectangle', 'outline', 'ribbon', 'round', 'compact'];
    const corners = ['top-start', 'top-end', 'bottom-start', 'bottom-end'];
    const batchLimit = 120;
    const refreshMs = 20000;
    const leaseMs = 30000;

    // Some themes keep an accessible h1 while displaying a separate title on wide screens.
    function productTitle(doc) {
        const heading = doc.querySelector('h1.page-title, h1[itemprop="name"], h1');
        const alternate = doc.querySelector('.product-info-main .page-title[data-ui-id="page-title-wrapper"]');
        for (const node of [heading, alternate]) {
            if (node) {
                const box = node.getBoundingClientRect();
                if (box.width > 1 && box.height > 1 && doc.defaultView.getComputedStyle(node).visibility === 'visible') {
                    return node;
                }
            }
        }
        return null;
    }

    function positiveId(value) {
        const number = Number(value);
        return Number.isInteger(number) && number > 0 && number <= 2147483647 ? number : 0;
    }

    function variantOption(detail, attributes) {
        const selectedValues = Object.entries(detail.selectedValues || {}).filter(([, value]) => positiveId(value));
        const complete = attributes.length > 0 && selectedValues.length === attributes.length
            && selectedValues.every(([key]) => attributes.includes(key));
        const selected = complete ? positiveId(detail.productIndex) : 0;
        return {selected, partial: selectedValues.length > 0 && !selected};
    }

    const variantConfigs = new WeakMap();

    function variantConfig(script) {
        const source = script.textContent;
        let config = variantConfigs.get(script);
        if (!config || config.source !== source) {
            const data = JSON.parse(source);
            config = {source, attributes: Object.keys(data.attributes || {}), index: data.index || {}};
            variantConfigs.set(script, config);
        }
        return config;
    }

    function readVariant(script) {
        const controls = script.parentElement.querySelectorAll(
            'select[data-attribute-id], input[data-attribute-id]:checked'
        );
        const values = Object.fromEntries(Array.from(controls, control => (
            [control.dataset.attributeId, positiveId(control.value)]
        )));
        const chosen = Object.values(values).filter(Boolean).length;
        if (!chosen) {
            return {selected: 0, partial: false};
        }
        const config = variantConfig(script);
        const {attributes, index} = config;
        if (chosen !== attributes.length || !attributes.every(key => values[key])) {
            return {selected: 0, partial: true};
        }
        const combination = attributes.map(key => values[key]).join('/');
        if (config.last !== combination) {
            const match = Object.keys(index).find(id => attributes.every(key => (
                values[key] === positiveId(index[id][key])
            )));
            config.selected = positiveId(match);
            config.last = combination;
        }
        return {selected: config.selected, partial: !config.selected};
    }

    function requestKey(surface, product, selected, item) {
        return item ? [surface, item].join('/') : [surface, product, selected || 0].join('/');
    }

    // Hyvä can initialize a second card when it scrolls into view. Its window event
    // has no card identity, so use each card's own controls after initialization.
    function listingSelection(states, detail, source, configurator, select) {
        const product = positiveId(detail.productId);
        const matches = Array.from(states).filter(state => state.configurable && state.product === product
            && state.card && (!source || state.card === source));
        const ambiguous = !source && new Set(matches.map(state => state.card)).size > 1;
        for (const state of matches) {
            const config = configurator(state);
            if (!config) {
                continue;
            }
            if (ambiguous) {
                const version = state.version;
                setTimeout(() => {
                    if (!state.marker.isConnected || version !== state.version) return;
                    try {
                        select(state, readVariant(configurator(state)));
                    } catch {
                        select(state, {selected: 0, partial: true});
                    }
                }, 0);
            } else {
                try {
                    select(state, variantOption(detail, variantConfig(config).attributes));
                } catch {
                    select(state, {selected: 0, partial: true});
                }
            }
        }
    }

    function moveTitleSlots(states, title, doc) {
        for (const state of states) {
            if (state.surface !== 'product') continue;
            for (const slot of state.slots) {
                if (!slot.isConnected || !slot.hasAttribute('data-kramkit-name')) continue;
                const focused = slot.contains(doc.activeElement) ? doc.activeElement : null;
                if (title.parentNode.moveBefore) {
                    title.parentNode.moveBefore(slot, title.nextSibling);
                } else {
                    title.after(slot);
                    focused?.focus({preventScroll: true});
                }
            }
        }
    }

    // A variant switch must clear the old claim immediately. Keep only the space of one price line.
    function reserveVariantPrice(state) {
        const slot = state.priceSlot;
        if (state.surface !== 'product' || !state.configurable || !slot?.isConnected) {
            return;
        }
        const height = Math.min(44, slot.offsetHeight);
        if (!height) {
            return;
        }
        const reserve = slot.ownerDocument.createElement('div');
        reserve.className = 'kpl-slot kpl-reserve';
        reserve.setAttribute('aria-hidden', 'true');
        reserve.style.blockSize = height + 'px';
        slot.replaceWith(reserve);
        state.priceReserve = reserve;
    }

    // Announce only the result of a selection. Periodic refreshes must stay silent.
    function announceSelection(state, labels, removed) {
        if (!state.status) return;
        if (!state.announce) {
            if (labels.length && state.removalNotice) {
                state.status.textContent = '';
                state.removalNotice = false;
            }
            return;
        }
        state.announce = false;
        if (!labels.length && !state.hadLabel) return;
        state.removalNotice = !labels.length;
        state.status.textContent = labels.length ? labels.map(label => label.text).join(' · ') : (removed || '');
        state.hadLabel = false;
    }

    function clearClaim(state) {
        // A partial change and its completed selection can arrive a few milliseconds apart.
        // Keep a removal notice up through both events, but never keep an old price claim.
        if (!state.removalNotice && state.status?.textContent) state.status.textContent = '';
    }

    function requestPlan(states, initial = false) {
        const plan = new Map();
        for (const state of states) {
            const quote = quoteSurfaces.includes(state.surface);
            if (quote ? !state.item : (state.partial || !state.product || !surfaceTypes.includes(state.surface))) {
                continue;
            }
            if (initial && state.configurable && state.surface === 'product' && !state.selected
                && state.marker?.dataset.kramkitAwaitSelection === '1') {
                continue;
            }
            const key = requestKey(state.surface, state.product, state.selected, state.item);
            if (!plan.has(key)) {
                const request = quote ? {surface: state.surface, item: state.item}
                    : {surface: state.surface, product: state.product, selected: state.selected || 0};
                plan.set(key, {request, placements: []});
            }
            plan.get(key).placements.push({state, version: state.version});
        }
        return plan;
    }

    function matchingPlacements(entry, row) {
        if (!entry || !row || requestKey(row.surface, row.product, row.selected, row.item)
            !== requestKey(entry.request.surface, entry.request.product, entry.request.selected, entry.request.item)) {
            return [];
        }
        return entry.placements.filter(({state, version}) => state.version === version && state.marker.isConnected);
    }

    function validityMs(now, boundary, elapsed) {
        return boundary > 0 ? Math.max(0, (boundary - now) * 1000 - elapsed) : Infinity;
    }

    function safeUrl(value, base, image = false) {
        if (typeof value !== 'string' || !value || /[\s\\\x00-\x1f\x7f]/.test(value)
            || /^\/(?:\/|%2f|%5c)/i.test(value)) {
            return '';
        }
        const rootRelative = value.startsWith('/');
        if (!rootRelative && !/^https:\/\//i.test(value) && !(image && /^http:\/\//i.test(value))) {
            return '';
        }
        try {
            const url = new URL(value, base);
            if (url.username || url.password || (url.protocol === 'http:' && new URL(base).protocol !== 'http:')) {
                return '';
            }
            return url.href;
        } catch {
            return '';
        }
    }

    function luminance(color) {
        const channels = color.slice(1).match(/../g).map(channel => parseInt(channel, 16) / 255);
        const [red, green, blue] = channels.map(value => (
            value <= 0.04045 ? value / 12.92 : Math.pow((value + 0.055) / 1.055, 2.4)
        ));
        return red * 0.2126 + green * 0.7152 + blue * 0.0722;
    }

    function foregroundColor(background, foreground) {
        const base = luminance(background);
        const text = luminance(foreground);
        const contrast = (Math.max(base, text) + 0.05) / (Math.min(base, text) + 0.05);
        if (contrast >= 4.5) {
            return foreground;
        }
        return (base + 0.05) / 0.05 >= 4.5 ? '#000000' : '#ffffff';
    }

    function start(loader) {
        const endpoint = new URL(loader.dataset.kramkitLabelEndpoint, location.href);
        if (endpoint.origin !== location.origin) {
            return;
        }

        const detailsText = loader.dataset.kramkitLabelDetails;
        const states = new Map();
        let refreshTimer;
        let expiryTimer;
        let requestNumber = 0;
        let pendingLocalSelection;
        let titleObserver;

        function element(tag, className) {
            const node = document.createElement(tag);
            node.className = className;
            return node;
        }

        function discoverQuoteRows() {
            document.querySelectorAll(quoteRowSelector).forEach(row => {
                const item = positiveId(row.querySelector('[data-cart-item]')?.dataset.cartItem
                    || window.Alpine?.$data?.(row)?.item?.item_id);
                const previous = row.querySelector('[data-kramkit-managed-quote]');
                if (previous && positiveId(previous.dataset.kramkitLabelItem) === item) {
                    return;
                }
                previous?.remove();
                if (!item) {
                    return;
                }
                const marker = document.createElement('span');
                marker.hidden = true;
                Object.assign(marker.dataset, {
                    kramkitLabelProduct: '0',
                    kramkitLabelItem: String(item),
                    kramkitLabelSurface: 'minicart',
                    kramkitManagedQuote: '1'
                });
                row.append(marker);
            });
        }

        function discover() {
            discoverQuoteRows();
            document.querySelectorAll(markerSelector).forEach(marker => {
                if (states.has(marker)) {
                    return;
                }
                const slider = marker.closest('[data-slider-type]');
                const originalSurface = marker.dataset.kramkitLabelSurface;
                const sliderType = slider?.dataset.sliderType;
                const surface = slider && originalSurface === 'list'
                    ? (['related', 'upsell', 'crosssell'].includes(sliderType) ? sliderType : 'widget')
                    : originalSurface;
                const image = surface === 'product' || marker.dataset.kramkitManagedQuote ? null
                    : marker.closest('a') || marker.parentElement;
                const quoteRow = surface === 'minicart' ? marker.closest(quoteRowSelector)
                    : marker.closest('.product-item, .cart.item, #checkout-cart-details li, #checkout-cart-details ul > div');
                const card = quoteSurfaces.includes(surface) ? quoteRow || marker.parentElement
                    : image?.closest(cardSelector) || image?.parentElement;
                const state = {
                    marker, image, card, surface,
                    item: positiveId(marker.dataset.kramkitLabelItem),
                    product: positiveId(marker.dataset.kramkitLabelProduct),
                    configurable: marker.dataset.kramkitLabelConfigurable === '1',
                    selected: positiveId(marker.dataset.kramkitLabelSelected),
                    partial: false,
                    version: 0,
                    slots: [],
                    signature: '',
                    expiry: null
                };
                if (state.configurable && !state.selected && !state.item) {
                    Object.assign(state, currentVariant(state));
                }
                if (state.configurable && surface === 'product' && !ticket) {
                    state.status = element('span', 'kpl-visually-hidden');
                    state.status.setAttribute('role', 'status');
                    state.status.setAttribute('aria-live', 'polite');
                    state.status.setAttribute('aria-atomic', 'true');
                    loader.after(state.status);
                    state.announce = Boolean(state.selected);
                }
                states.set(marker, state);
            });

            for (const [marker, state] of states) {
                if (!marker.isConnected) {
                    remove(state);
                    state.priceReserve?.remove();
                    state.status?.remove();
                    states.delete(marker);
                }
            }
        }

        function configurator(state) {
            return (state.surface === 'product' ? document.getElementById('product_addtocart_form') : state.card)
                ?.querySelector(`[data-product-id="${state.product}"] script[type="application/json"]`);
        }

        function currentVariant(state) {
            const config = configurator(state);
            if (!config) {
                return {};
            }
            try {
                return readVariant(config);
            } catch {
                return {selected: 0, partial: true};
            }
        }

        function remove(state) {
            clearClaim(state);
            if (state.slots.length) {
                state.slots.forEach(slot => slot.remove());
                state.image?.classList.remove('kpl-image-anchor');
            }
            state.slots = [];
            state.priceSlot = null;
            state.measuredTitle = false;
            state.signature = '';
            state.expiry = null;
        }

        function watchTitle(title) {
            if (titleObserver || typeof ResizeObserver !== 'function') {
                return;
            }
            const heading = document.querySelector('h1.page-title');
            if (heading && document.querySelector('.product-info-main .page-title[data-ui-id="page-title-wrapper"]')) {
                titleObserver = new ResizeObserver(() => {
                    const visible = productTitle(document);
                    if (visible && title !== visible) {
                        title = visible;
                        moveTitleSlots(states.values(), visible, document);
                        // An active holdout uses the visible title as its measurement anchor.
                        if (Array.from(states.values()).some(state => state.measuredTitle)) schedule(0);
                    }
                });
                titleObserver.observe(heading);
            }
        }

        function cardTargets(state) {
            const {surface, card, image, marker, product} = state;
            if (surface === 'product') {
                // Luma's price row is a table with negative mobile margins. Insert outside the row.
                const price = document.querySelector('.product-info-main .product-info-price')
                    || document.querySelector(`[id="product-price-${product}"]`)?.closest('.price-box');
                const name = productTitle(document);
                watchTitle(name);
                return {
                    name,
                    price,
                    photo: document.querySelector('#gallery, .product.media'),
                    fallback: price || document.querySelector('.product-info-main')?.firstElementChild || marker
                };
            }
            let name = card?.querySelector('.product-item-name, .product-item-link, .product-title, [x-text="item.product_name"]')
                || card?.querySelector('strong a, strong');
            if (quoteSurfaces.includes(surface)) {
                name = name?.closest('.product-item-name, .product-item-name-block, p, strong') || name;
            }
            if (name?.parentElement.matches('.product-item-name, strong')) {
                name = name.parentElement;
            }
            return {
                name,
                price: card?.querySelector('.price-box, .price-container'),
                photo: image || card?.querySelector('img')?.parentElement,
                fallback: name || image || marker
            };
        }

        function caption(label) {
            const link = safeUrl(label.url, location.href);
            const badge = element(link ? 'a' : 'span', 'kpl-badge');
            badge.classList.add('kpl-badge--' + (styles.includes(label.style) ? label.style : 'pill'));
            if (link) {
                badge.href = link;
            }
            const color = /^#[0-9a-f]{6}$/i.test(label.color) ? label.color : '#005444';
            const foreground = /^#[0-9a-f]{6}$/i.test(label.foreground) ? label.foreground : '#ffffff';
            if (Number.isInteger(label.scale) && label.scale >= 90 && label.scale <= 150 && label.scale !== 100) {
                badge.style.fontSize = 'max(13px, ' + (label.scale * 0.00875) + 'rem, ' + (label.scale * 0.14) + 'px)';
            }
            if (Number.isInteger(label.radius) && label.radius >= 0 && label.radius <= 48) {
                badge.style.borderRadius = label.radius + 'px';
            }
            if (Number.isInteger(label.border) && label.border >= 0 && label.border <= 6) {
                badge.style.borderWidth = label.border + 'px';
                badge.style.borderColor = 'currentColor';
            }
            badge.style.setProperty('--kpl-color', color);
            badge.style.setProperty('--kpl-foreground', foregroundColor(color, foreground));

            const imageUrl = safeUrl(label.image, location.href, true);
            if (imageUrl) {
                const image = element('img', 'kpl-badge__image');
                image.src = imageUrl;
                image.alt = '';
                image.loading = 'lazy';
                image.width = 20;
                image.height = 20;
                badge.append(image);
            }

            const text = element('span', 'kpl-badge__text');
            text.dir = 'auto';
            text.textContent = label.text;
            badge.append(text);
            if (label.short_text && label.short_text !== label.text) {
                text.classList.add('kpl-badge__text--full');
                const short = element('span', 'kpl-badge__text kpl-badge__text--short');
                short.dir = 'auto';
                short.textContent = label.short_text;
                badge.append(short);
            }
            return badge;
        }

        function appendDetail(slot, label) {
            if (!label.detail) {
                return;
            }
            const details = element('details', 'kpl-detail');
            const summary = element('summary', 'kpl-detail__toggle');
            const body = element('div', 'kpl-detail__body');
            summary.textContent = detailsText;
            summary.setAttribute('aria-label', label.text + ' ' + detailsText);
            body.dir = 'auto';
            body.textContent = label.detail;
            details.append(summary, body);
            slot.append(details);
        }

        function place(state, label, targets) {
            const position = label.position;
            const corner = corners.includes(position);
            const badge = caption(label);
            const slot = element('div', 'kpl-slot');
            if (position === 'name' && state.surface === 'product') {
                slot.setAttribute('data-kramkit-name', '');
            }
            if (position === 'price' && state.surface === 'product' && state.configurable) {
                state.priceSlot = slot;
            }

            if (corner) {
                slot.classList.add(position.endsWith('-start') ? 'kpl-slot--start' : 'kpl-slot--end');
            }
            slot.append(badge);
            appendDetail(slot, label);

            if (corner && state.image?.matches('a') && badge.tagName !== 'A' && !label.detail
                && Array.from(label.short_text || label.text).length <= 42
                && state.image.getBoundingClientRect().width >= 110) {
                // Keep the offer out of the image link's accessible name.
                const accessible = element('span', 'kpl-visually-hidden');
                accessible.textContent = label.text;
                accessible.dir = 'auto';
                state.image.after(accessible);
                state.image.classList.add('kpl-image-anchor');
                slot.classList.add('kpl-slot--overlay', 'kpl-slot--' + position);
                if (Number.isInteger(label.inset) && label.inset >= 0 && label.inset <= 32) {
                    slot.style.insetInline = label.inset + 'px';
                    slot.style[position.startsWith('top-') ? 'insetBlockStart' : 'insetBlockEnd'] = label.inset + 'px';
                }
                slot.setAttribute('aria-hidden', 'true');
                state.image.append(slot);
                state.slots.push(accessible, slot);
                return;
            }

            const besideImage = corner || position === 'above' || position === 'below';
            const before = position === 'above' || (corner && position.startsWith('top-'));
            if (besideImage && state.surface === 'product' && targets.photo) {
                // Keep the label within the gallery's grid cell and outside its interaction layer.
                if (before) {
                    targets.photo.prepend(slot);
                } else {
                    targets.photo.append(slot);
                }
            } else {
                // A separate offer link or a long caption belongs in the card's content column.
                const target = (besideImage ? targets.name || targets.photo : targets[position]) || targets.fallback;
                if (before) {
                    target.before(slot);
                } else {
                    target.after(slot);
                }
            }
            state.slots.push(slot);
        }

        function render(state, labels, validity, targets) {
            const signature = JSON.stringify(labels);
            if (signature !== state.signature || state.slots.some(slot => !slot.isConnected)) {
                remove(state);
                if (labels.length && state.priceReserve) {
                    state.priceReserve.remove();
                    state.priceReserve = null;
                }
                if (labels.length) {
                    targets ??= cardTargets(state);
                }
                for (const label of labels) {
                    place(state, label, targets);
                }
                state.signature = signature;
            }
            announceSelection(state, labels, loader.dataset.kramkitLabelRemoved);
            state.expiry = labels.length ? {
                wall: Date.now() + validity,
                monotonic: performance.now() + validity
            } : null;
        }

        function sweep() {
            clearTimeout(expiryTimer);
            let next = Infinity;
            for (const state of states.values()) {
                if (!state.expiry) {
                    continue;
                }
                const delay = Math.min(state.expiry.wall - Date.now(), state.expiry.monotonic - performance.now());
                if (delay <= 0) {
                    remove(state);
                } else {
                    next = Math.min(next, delay);
                }
            }
            if (next < Infinity) {
                expiryTimer = setTimeout(sweep, Math.ceil(next));
            }
        }

        function schedule(delay) {
            clearTimeout(refreshTimer);
            if (!document.hidden) {
                refreshTimer = setTimeout(refresh, delay);
            }
        }

        async function fetchChunk(entries, round) {
            const originWall = Date.now();
            const originMonotonic = performance.now();
            const headers = new Headers({'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest'});
            document.dispatchEvent(new CustomEvent('kramkit-labels:request', {detail: {headers}}));
            const response = await fetch(endpoint, {
                method: 'POST',
                credentials: 'same-origin',
                cache: 'no-store',
                redirect: 'error',
                headers,
                body: JSON.stringify({requests: entries.map(entry => entry.request)}),
                signal: AbortSignal.timeout(8000)
            });
            if (!response.ok) {
                throw new Error('Product label request failed.');
            }

            const data = await response.json();
            if (document.hidden || round !== requestNumber || !Number.isFinite(data.evaluatedAt)
                || !Array.isArray(data.rows)) {
                return refreshMs;
            }

            // Use the whole round trip as an upper bound for response age at receipt.
            const elapsed = Math.max(performance.now() - originMonotonic, Date.now() - originWall);
            const boundaryMs = validityMs(data.evaluatedAt, data.transition, elapsed);
            let nextRefresh = Math.min(refreshMs, Math.max(250, boundaryMs));
            data.rows.forEach((row, index) => {
                const placements = matchingPlacements(entries[index], row);
                if (!placements.length) {
                    return;
                }
                const labels = Array.isArray(row.labels) ? row.labels.filter(label => (
                    label && typeof label.text === 'string' && label.text.trim()
                    && Number.isFinite(label.end) && validityMs(data.evaluatedAt, label.end, elapsed) > 0
                )) : [];
                const expires = Math.min(boundaryMs, leaseMs - elapsed,
                    ...labels.map(label => validityMs(data.evaluatedAt, label.end, elapsed)));
                if (labels.length) {
                    nextRefresh = Math.min(nextRefresh, Math.max(250, expires));
                }
                for (const {state} of placements) {
                    if (expires <= 0 || !labels.length) {
                        render(state, [], 0);
                        continue;
                    }
                    const detail = {
                        row, labels: labels.slice(), marker: state.marker, card: state.card, image: state.image,
                        targets: cardTargets(state), validity: expires, elapsed
                    };
                    document.dispatchEvent(new CustomEvent('kramkit-labels:before-render', {detail}));
                    // A holdout can omit a label, never inject an unverified claim.
                    const visible = Array.isArray(detail.labels) ? labels.filter(label => detail.labels.includes(label)) : labels;
                    const lease = Number.isFinite(detail.validity) && detail.validity > 0
                        ? Math.min(detail.validity, expires) : expires;
                    nextRefresh = Math.min(nextRefresh, Math.max(250, lease));
                    render(state, visible, lease, detail.targets);
                    state.measuredTitle = state.surface === 'product' && Array.isArray(row.insights)
                        && row.insights.some(item => item.arm === 'control' || item.arm === 'treatment');
                    const nodes = state.slots.map(slot => slot.querySelector('.kpl-badge')).filter(Boolean);
                    detail.badges = nodes.map((node, i) => ({node, family: visible[i].family}));
                    document.dispatchEvent(new CustomEvent('kramkit-labels:rendered', {detail}));

                }
            });
            sweep();
            return nextRefresh;
        }

        async function refresh() {
            discover();
            sweep();
            const round = ++requestNumber;
            const entries = Array.from(requestPlan(states.values(), round === 1).values());
            if (!entries.length && round === 1 && states.size) {
                // A cached hint must never block later publication changes on an open page.
                schedule(refreshMs);
            }
            if (document.hidden || !entries.length) {
                return;
            }
            const requests = [];
            for (let index = 0; index < entries.length; index += batchLimit) {
                requests.push(fetchChunk(entries.slice(index, index + batchLimit), round));
            }
            const settled = await Promise.allSettled(requests);
            if (round === requestNumber) {
                schedule(Math.min(...settled.map(reply => reply.status === 'fulfilled' ? reply.value : 5000)));
            }
        }

        function select(state, {selected, partial}) {
            selected = positiveId(selected);
            if (state.selected === selected && state.partial === partial) {
                return;
            }
            if (state.status) {
                state.hadLabel = state.hadLabel || state.slots.length > 0;
                state.announce = true;
            }
            reserveVariantPrice(state);
            remove(state);
            ++state.version;
            ++requestNumber;
            state.selected = selected;
            state.partial = partial;
            if (partial) announceSelection(state, [], loader.dataset.kramkitLabelRemoved);
            schedule(30);
        }

        function restart() {
            ++requestNumber;
            for (const state of states.values()) {
                remove(state);
            }
            schedule(0);
        }

        // No draft content is embedded in the cacheable page. Consume the fragment once.
        const ticket = location.hash.match(/^#kpl-preview=([a-f0-9]{64})(?:&probe=(product|list|related|upsell|widget)-([1-9][0-9]*))?$/);
        if (ticket) {
            const live = new URL(location.href);
            live.hash = '';
            live.searchParams.delete('kpl_preview');
            history.replaceState(null, '', live.pathname + live.search);
            discover();
            const surface = ticket[2] || 'product';
            const main = Array.from(states.values()).find(state => state.surface === surface
                && (!ticket[3] || state.product === Number(ticket[3])));
            const banner = element('div', 'kpl-preview');
            const notice = element('span', 'kpl-preview__notice');
            const exit = element('button', 'kpl-preview__exit');
            exit.type = 'button';
            exit.textContent = loader.dataset.kramkitPreviewExit;
            exit.addEventListener('click', () => location.reload());
            notice.setAttribute('role', 'status');
            notice.textContent = loader.dataset.kramkitPreviewOpen;
            banner.append(notice, exit);
            if (!ticket[2] || window.parent === window) {
                document.body.prepend(banner);
            }
            let closed = false;
            const expire = () => {
                closed = true;
                if (main) {
                    remove(main);
                }
                notice.textContent = loader.dataset.kramkitPreviewError;
                if (ticket[2]) {
                    document.documentElement.dataset.kplProbe = main ? 'expired' : 'missing';
                }
            };
            if (!main) {
                expire();
                return;
            }
            window.addEventListener('pagehide', expire, {once: true});
            document.addEventListener('change', event => {
                if (event.target.closest?.('#product_addtocart_form')) {
                    expire();
                }
            }, true);
            document.addEventListener('submit', event => {
                event.preventDefault();
                event.stopImmediatePropagation();
                expire();
            }, true);
            const started = Date.now();
            fetch(endpoint, {
                method: 'POST', cache: 'no-store', credentials: 'same-origin', redirect: 'error',
                headers: {'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest'},
                body: JSON.stringify({preview: ticket[1], product: main.product, surface}),
                signal: AbortSignal.timeout(8000)
            }).then(response => response.json()).then(data => {
                const deadline = started + data.remaining * 1000;
                const validity = deadline - Date.now();
                if (closed || !Array.isArray(data.labels) || !(validity > 0 && validity <= 90000)) {
                    expire();
                    return;
                }
                render(main, data.labels, validity);
                if (ticket[2]) {
                    main.marker.dataset.kplSample = 'true';
                    document.documentElement.dataset.kplProbe = 'ready';
                }
                setTimeout(expire, validity);
                document.addEventListener('visibilitychange', () => {
                    if (Date.now() >= deadline) {
                        expire();
                    }
                });
            }).catch(expire);
            return;
        }

        document.addEventListener('kramkit-labels:refresh', restart);
        document.addEventListener('kramkit-label-selection', event => {
            discover();
            const card = event.target.closest(cardSelector);
            const product = positiveId(event.detail.product);
            for (const state of states.values()) {
                if (state.configurable && state.product === product
                    && (card ? state.card === card : state.surface === 'product')) {
                    select(state, {selected: event.detail.selected, partial: Boolean(event.detail.partial)});
                }
            }
        });

        // Some responsive theme configurations initialize option components only after interaction.
        // Reconcile the checked native inputs against the variant index after their change handlers run.
        let pendingOptions;
        document.addEventListener('change', event => {
            const input = event.target;
            if (!input.matches?.('[name^="super_attribute["][data-attribute-id]')) {
                return;
            }
            const form = input.closest('#product_addtocart_form');
            if (!form) {
                return;
            }
            discover();
            clearTimeout(pendingOptions);
            const sync = () => {
                for (const state of states.values()) {
                    if (state.configurable && state.surface === 'product' && configurator(state)) {
                        select(state, currentVariant(state));
                    }
                }
            };
            sync();
            pendingOptions = setTimeout(sync, 100);
        }, true);

        // Hyvä dispatches listing selection events on window. Scope an interaction to its card.
        for (const action of ['click', 'change', 'keydown']) {
            document.addEventListener(action, event => {
                const card = event.target.closest?.(cardSelector);
                pendingLocalSelection = card;
                if (!card) {
                    return;
                }
                setTimeout(() => {
                    if (pendingLocalSelection === card) {
                        pendingLocalSelection = null;
                    }
                }, 0);
            }, true);
        }

        window.addEventListener('listing-configurable-selection-changed', event => {
            discover();
            listingSelection(states.values(), event.detail, pendingLocalSelection, configurator, select);
        });

        window.addEventListener('configurable-selection-changed', event => {
            discover();
            const product = positiveId(event.detail.productId);
            for (const state of states.values()) {
                if (state.product === product && state.surface === 'product' && state.configurable) {
                    const config = configurator(state);
                    try {
                        const attributes = config ? variantConfig(config).attributes : [];
                        select(state, variantOption(event.detail, attributes));
                    } catch {
                        select(state, {selected: 0, partial: true});
                    }
                }
            }
        });

        document.addEventListener('keydown', event => {
            const open = event.target.closest?.('.kpl-detail[open]');
            if (event.key === 'Escape' && open) {
                open.open = false;
                open.querySelector('summary').focus();
                event.stopPropagation();
            }
        });

        new MutationObserver(records => {
            const externalMarker = markerSelector + ':not([data-kramkit-managed-quote])';
            const addedOrRemoved = externalMarker + ', ' + quoteRowSelector;
            if (records.some(record => record.type === 'attributes'
                || [...record.addedNodes, ...record.removedNodes].some(node => (
                    node.nodeType === 1 && (node.matches(addedOrRemoved) || node.querySelector(addedOrRemoved))
                )))) {
                ++requestNumber;
                schedule(50);
            }
        }).observe(document.body, {
            childList: true, subtree: true, attributes: true, attributeFilter: ['data-cart-item']
        });

        let lastAudience;
        window.addEventListener('private-content-loaded', event => {
            const customer = event.detail?.data?.customer;
            const audience = JSON.stringify(customer || {});
            const changed = lastAudience !== undefined && lastAudience !== audience;
            lastAudience = audience;
            if (changed || Array.from(states.values()).some(state => quoteSurfaces.includes(state.surface))
                || document.querySelector(quoteRowSelector)) {
                restart();
            }
        });
        document.addEventListener('visibilitychange', restart);
        window.addEventListener('pagehide', restart);
        window.addEventListener('pageshow', event => {
            if (event.persisted) {
                restart();
            }
        });
        // Returning from another tab is already covered by visibilitychange. Focusing
        // a form or the browser chrome must not empty every label or send a duplicate batch.
        schedule(0);
    }

    if (typeof module === 'object' && module.exports) {
        module.exports = {
            positiveId, variantOption, requestKey, requestPlan, matchingPlacements, validityMs, safeUrl,
            foregroundColor, reserveVariantPrice, productTitle, readVariant, variantConfig, listingSelection, moveTitleSlots,
            announceSelection, clearClaim
        };
    } else {
        const loader = document.querySelector('[data-kramkit-label-endpoint]');
        if (loader) {
            start(loader);
        }
    }
}());
