(function () {
    'use strict';

    // Allow subpixel rounding at edges when comparing text with native price boxes.
    function overlaps(a, b) {
        return Math.min(a.right, b.right) - Math.max(a.left, b.left) > 1
            && Math.min(a.bottom, b.bottom) - Math.max(a.top, b.top) > 1;
    }

    function clipped(rect, box, x = true, y = true) {
        return (x && (rect.left < box.left - 1 || rect.right > box.right + 1))
            || (y && (rect.top < box.top - 1 || rect.bottom > box.bottom + 1));
    }

    function inspect(doc, sample) {
        const win = doc.defaultView;
        const findings = new Set();
        const root = sample.kind === 'product' ? doc : doc.querySelector('[data-kpl-sample]')
            ?.closest('.product-item, [data-container^="product-"], [data-slider-type] li');
        const badges = Array.from(doc.querySelectorAll('.kpl-slot .kpl-badge'));
        if (!badges.length || !root) {
            return ['missing'];
        }
        const native = selector => Array.from(root.querySelectorAll(selector)).filter(node =>
            node.getClientRects().length && !node.closest('.kpl-slot'));
        const prices = native('.price-box .price, .price-container .price, [data-price-type] .price');
        const controls = native('#product-addtocart-button, button.tocart, button[name="add"], [data-role="tocart"]');
        const images = native('a img');
        if (!prices.length) {
            findings.add('anchor');
        }
        if (doc.documentElement.scrollWidth > win.innerWidth + 1) {
            findings.add('wide');
        }
        for (const badge of badges) {
            const rect = badge.getBoundingClientRect();
            if (!rect.height || !rect.width || rect.left < -1 || rect.right > win.innerWidth + 1
                || badge.scrollWidth > badge.clientWidth + 1 || badge.scrollHeight > badge.clientHeight + 1) {
                findings.add('clipped');
            }
            for (let node = badge; node && node !== doc.body; node = node.parentElement) {
                const style = win.getComputedStyle(node);
                if (style.visibility === 'hidden' || style.opacity === '0' || style.display === 'none'
                    || clipped(rect, node.getBoundingClientRect(), style.overflowX !== 'visible', style.overflowY !== 'visible')) {
                    findings.add('clipped');
                }
            }
            for (const [code, nodes] of [['price', prices], ['button', controls], ['crowded', badges]]) {
                if (nodes.some(node => node !== badge && overlaps(rect, node.getBoundingClientRect()))) {
                    findings.add(code);
                }
            }
            // A decorative corner overlay is safe when taps still reach the original image link.
            for (const image of images) {
                const bounds = image.getBoundingClientRect();
                if (!overlaps(rect, bounds)) {
                    continue;
                }
                const x = (Math.max(rect.left, bounds.left) + Math.min(rect.right, bounds.right)) / 2;
                const y = (Math.max(rect.top, bounds.top) + Math.min(rect.bottom, bounds.bottom)) / 2;
                const hit = doc.elementFromPoint(x, y);
                if (hit?.closest('a') !== image.closest('a')) {
                    findings.add('image');
                }
            }
        }
        return Array.from(findings);
    }

    if (typeof module === 'object' && module.exports) {
        module.exports = {overlaps, clipped, inspect};
        return;
    }

    const app = document.querySelector('[data-fit-endpoint]');
    const words = JSON.parse(app.dataset.copy);
    const summary = app.querySelector('[data-summary]');
    const results = app.querySelector('[data-results]');
    const ticket = location.hash.match(/^#kpl-fit=([a-f0-9]{64})$/);
    const wait = ms => new Promise(resolve => setTimeout(resolve, ms));
    history.replaceState(null, '', location.pathname + location.search);
    let expired = false;
    function expire() {
        expired = true;
        app.querySelector('[data-title]').textContent = '';
        results.replaceChildren();
        summary.textContent = words.expired;
    }
    function make(tag, parent, text = '') {
        const node = document.createElement(tag);
        node.textContent = text;
        parent.append(node);
        return node;
    }
    function build(sample) {
        const row = make('article', results);
        const header = make('header', row);
        make('strong', header, words[sample.kind] + (sample.width ? ' · ' + sample.width + ' px' : ''));
        const outcome = make('span', header, words.checking);
        return async function () {
            let findings = [];
            if (sample.skip) {
                findings = [sample.skip === 'category' ? 'noCategory' : 'ineligible'];
            } else {
                try {
                    const target = new URL(sample.url);
                    if (target.origin !== location.origin) {
                        throw new Error();
                    }
                    const holder = make('section', row);
                    holder.setAttribute('data-collapsed', '');
                    holder.setAttribute('aria-hidden', 'true');
                    const frame = make('iframe', holder);
                    frame.setAttribute('sandbox', 'allow-same-origin allow-scripts');
                    frame.setAttribute('referrerpolicy', 'no-referrer');
                    frame.tabIndex = -1;
                    frame.title = words[sample.kind] + ' · ' + sample.width;
                    frame.width = String(sample.width);
                    frame.height = sample.width === 390 ? '844' : '900';
                    frame.src = target.href + sample.fragment;
                    const end = Date.now() + 16000;
                    while (!expired && Date.now() < end && !frame.contentDocument?.documentElement?.dataset.kplProbe) {
                        await wait(100);
                    }
                    const doc = frame.contentDocument;
                    const state = doc?.documentElement?.dataset.kplProbe;
                    if (state !== 'ready') {
                        holder.remove();
                        findings = [state === 'missing' ? 'missing' : 'unavailable'];
                    } else {
                        await Promise.race([doc.fonts.ready, wait(1200)]);
                        doc.querySelector('.kpl-badge')?.scrollIntoView({block: 'center', behavior: 'instant'});
                        await wait(350);
                        findings = inspect(doc, sample);
                        const toggle = make('button', header, words.open);
                        toggle.setAttribute('aria-expanded', 'false');
                        toggle.addEventListener('click', () => {
                            const hidden = holder.toggleAttribute('data-collapsed');
                            holder.setAttribute('aria-hidden', String(hidden));
                            frame.tabIndex = hidden ? -1 : 0;
                            toggle.setAttribute('aria-expanded', String(!hidden));
                            toggle.textContent = hidden ? words.open : words.close;
                        });
                    }
                } catch {
                    findings = ['unavailable'];
                }
            }
            const unchecked = findings.some(code => ['missing', 'ineligible', 'noCategory', 'unavailable'].includes(code));
            const level = unchecked ? 'incomplete' : findings.length ? 'review' : 'pass';
            outcome.dataset.level = level;
            outcome.textContent = [words[level], ...findings.map(code => words[code])].join(' · ');
            return level === 'pass';
        };
    }

    async function run() {
        if (!ticket || new URL(app.dataset.fitEndpoint).origin !== location.origin) {
            return expire();
        }
        const start = Date.now();
        const reply = await fetch(app.dataset.fitEndpoint, {
            method: 'POST', credentials: 'same-origin', redirect: 'error', cache: 'no-store',
            headers: {'X-Requested-With': 'XMLHttpRequest', 'Content-Type': 'application/json'},
            body: JSON.stringify({preview: ticket[1], product: 0, surface: 'fit'}),
            signal: AbortSignal.timeout(10000)
        });
        const {labels: plan, remaining} = await reply.json();
        const deadline = start + remaining * 1000;
        if (!reply.ok || expired || !Array.isArray(plan?.cases) || !(remaining > 0 && remaining <= 90)
            || Date.now() >= deadline) {
            return expire();
        }
        setTimeout(expire, deadline - Date.now());
        document.addEventListener('visibilitychange', () => { if (Date.now() >= deadline) { expire(); } });
        app.querySelector('[data-title]').textContent = [words.draft + (plan.campaign ? ' #' + plan.campaign : ''),
            plan.name, plan.store, plan.sku, plan.at + ' UTC'].join(' · ');
        summary.textContent = words.checking;
        const tasks = plan.cases.map(build);
        let passed = 0;
        // Two pages at once bound the load on a cold storefront.
        while (tasks.length && !expired) {
            const outcomes = await Promise.all(tasks.splice(0, 2).map(task => task()));
            passed += outcomes.filter(Boolean).length;
        }
        if (!expired) {
            summary.textContent = words.finish.replace('%1', passed).replace('%2', plan.cases.length);
        }
    }
    window.addEventListener('pagehide', expire, {once: true});
    run().catch(expire);
}());
