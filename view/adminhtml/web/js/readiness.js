define(['mage/translate'], function ($t) {
    'use strict';

    const marker = '[data-kramkit-label-product]';

    function request(url, options = {}) {
        return fetch(url, {credentials: 'omit', referrerPolicy: 'no-referrer', ...options});
    }

    function surfaceMarkers(html, surface, product) {
        return Array.from(html.querySelectorAll(marker)).filter(node => {
            const slider = node.closest('[data-slider-type]')?.dataset.sliderType;
            const original = node.dataset.kramkitLabelSurface;
            const placement = slider && original === 'list'
                ? (['related', 'upsell', 'crosssell'].includes(slider) ? slider : 'widget') : original;
            const needsProduct = surface === 'product' || surface === 'list';
            return placement === surface && (!needsProduct || !product || node.dataset.kramkitLabelProduct === product);
        });
    }

    function productTargets(html, product) {
        const anchors = {
            'h1.page-title, h1[itemprop="name"], h1': $t('name'),
            [`.product-info-main .product-info-price, [id="product-price-${product}"]`]: $t('price'),
            '#gallery, .product.media': $t('gallery')
        };

        return Object.entries(anchors).filter(([selector]) => !html.querySelector(selector)).map(([, label]) => label);
    }

    function labelAsset(html, selector) {
        return html.querySelector(selector)
            || html.querySelector('template[data-kramkit-gallery]')?.content.querySelector(selector);
    }

    async function assets(html, url, signal, requiredScript) {
        const assets = {
            style: labelAsset(html, 'link[rel="stylesheet"][href*="KramKit_ProductLabels/css/labels.css"]')?.getAttribute('href'),
            script: labelAsset(html, 'script[src*="KramKit_ProductLabels/js/labels.js"]')?.getAttribute('src')
        };
        const failures = [];
        if (!assets.style && !labelAsset(html, 'style[data-kramkit-style]')?.textContent.includes('.kpl-badge')) {
            failures.push($t('The Product Labels stylesheet is missing from the sample page. Check static deployment and clear affected page caches.'));
        }
        if (requiredScript && (!assets.script || !html.querySelector('[data-kramkit-label-endpoint]'))) {
            failures.push($t('The dynamic renderer or batch endpoint is missing. Check the theme’s body-end layout and refresh page caches.'));
        }
        if (failures.length) {
            return failures;
        }
        await Promise.all(Object.values(assets).filter(Boolean).map(async function (path) {
            const asset = new URL(path, url);
            if (!['http:', 'https:'].includes(asset.protocol)) {
                return;
            }
            try {
                const response = await request(asset, {method: 'HEAD', signal});
                if (!response.ok) {
                    failures.push($t('A declared static asset returned HTTP %1. Check deployment for this theme and locale.')
                        .replace('%1', response.status));
                }
            } catch (error) {
                if (!signal.aborted) {
                    failures.push($t('A declared static asset could not be read from Admin. Check it in the sample page’s browser network panel.'));
                }
            }
        }));
        return failures;
    }

    function observe(url, signal) {
        return request(url, {signal, headers: {Accept: 'text/html'}}).then(async function (result) {
            if (!result.ok || !(result.headers.get('content-type') || '').includes('text/html')) {
                throw new Error($t('The sample did not return a storefront HTML page (HTTP %1). Check the store URL and open the sample.')
                    .replace('%1', result.status));
            }
            const template = document.createElement('template');

            // Inert template content keeps scripts, custom elements and embedded resources inactive.
            template.innerHTML = await result.text();
            return {html: template.content, url: result.url || url};
        });
    }

    return function (config, root) {
        const button = root.querySelector('[data-kk-run-checks]');
        if (!button) {
            return;
        }

        const {product, store, enabled} = root.querySelector('[data-kk-checks]').dataset;
        const status = root.querySelector('[data-kk-checks-status]');
        const checks = Array.from(root.querySelectorAll('[data-kk-check-page]'));
        button.hidden = !checks.length;
        button.addEventListener('click', async function () {
            button.disabled = true;
            status.textContent = $t('Checking public storefront pages…');
            const saved = new Map();
            const assetChecks = new Map();
            const controller = new AbortController();
            const timeout = setTimeout(() => controller.abort(), 12000);

            try {
                for (const link of checks) {
                    const row = link.closest('[data-kk-surface]');
                    const evidence = row.querySelector('[data-kk-evidence]');
                    const surface = row.dataset.kkSurface;

                    try {
                        if (!saved.has(link.href)) {
                            saved.set(link.href, observe(link.href, controller.signal));
                        }
                        const {html, url} = await saved.get(link.href);
                        const actualStore = labelAsset(html, '[data-kramkit-store-code]')?.dataset.kramkitStoreCode;
                        if (actualStore && actualStore !== store) {
                            evidence.textContent = $t('The storefront served store view %1. Check the base URL, store code and CDN cache keys.')
                                .replace('%1', actualStore);
                            continue;
                        }
                        const markers = surfaceMarkers(html, surface, product);
                        const mode = markers.length && markers.every(node => node.hasAttribute('data-kramkit-static'))
                            ? 'static' : 'dynamic';
                        if (!markers.length) {
                            if (enabled === '0') {
                                evidence.textContent = $t('No label placement was observed. Storefront labels are disabled at this scope.');
                                continue;
                            }
                            const expected = surface === 'product' || surface === 'list';
                            evidence.textContent = expected
                                ? $t('No matching placement marker. Confirm this SKU renders here, then check the theme layout or image role and refresh page caches.')
                                : $t('No placement marker in this sample. Confirm the widget or linked products render on the page, then check their native image role.');
                            continue;
                        }
                        const assetKey = url + '\n' + mode;
                        if (!assetChecks.has(assetKey)) {
                            assetChecks.set(assetKey, assets(html, url, controller.signal, mode === 'dynamic'));
                        }
                        const issues = (await assetChecks.get(assetKey)).slice();
                        if (enabled === '0') {
                            issues.push($t('This store view is disabled in configuration. Check for stale storefront HTML and verify the selected store URL.'));
                        }
                        if (surface === 'product') {
                            const missing = productTargets(html, product);
                            if (missing.length) {
                                issues.push($t('Theme anchors missing in HTML: %1. Check the rendered page and fallback position.')
                                    .replace('%1', missing.join(', ')));
                            }
                        }
                        const markerSummary = mode === 'static' ? $t('%1 static placement markers found.')
                            : $t('%1 placement markers found for the renderer.');
                        evidence.textContent = [markerSummary.replace('%1', markers.length), ...issues].join(' ');
                    } catch (error) {
                        evidence.textContent = controller.signal.aborted
                            ? $t('The live check timed out. Open the sample directly.')
                            : (error instanceof TypeError
                                ? $t('The public response could not be read from Admin. Open the sample directly and verify the theme in its own storefront origin.')
                                : error.message);
                    }
                }
                status.textContent = $t('Live checks finished. Review the evidence for each surface.');
            } finally {
                clearTimeout(timeout);
                button.disabled = false;
            }
        });
    };
});
