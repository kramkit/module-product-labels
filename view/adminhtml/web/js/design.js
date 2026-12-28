define(['mage/translate'], function ($t) {
    'use strict';

    return function (config, root) {
        const form = root.querySelector('[data-kk-campaign]');
        const source = root.querySelector('[data-kk-design]');
        source?.addEventListener('change', function () {
            if (!source.value) {
                return;
            }
            const design = JSON.parse(source.value);
            for (const key of ['style', 'color', 'foreground', 'position', 'scale', 'border', 'radius', 'inset']) {
                const input = form.elements.namedItem('campaign[' + key + ']');
                if (input && Object.hasOwn(design, key)) {
                    input.value = design[key];
                    input.dispatchEvent(new Event('change', {bubbles: true}));
                }
            }
            source.value = '';
        });

        const button = root.querySelector('[data-kk-theme]');
        const status = root.querySelector('[data-kk-theme-status]');
        const fit = root.querySelector('[data-kk-fit]');
        async function preview(event) {
            const check = event.currentTarget === fit;
            const tab = window.open('about:blank', '_blank');
            if (!tab) {
                status.textContent = $t('Allow a new tab for this preview.');
                return;
            }
            tab.opener = null;
            button.disabled = fit.disabled = true;
            status.textContent = $t('Preparing storefront preview…');
            try {
                const fields = new FormData(form);
                root.querySelectorAll('[data-kk-context] [name]').forEach(input => fields.set(input.name, input.value));
                if (check) {
                    fields.set('fit', '1');
                    fields.set('category', root.querySelector('[data-fit-category]').value);
                    fields.set('related', root.querySelector('[data-fit-related]').value);
                }
                const response = await fetch(button.dataset.url, {
                    method: 'POST', credentials: 'same-origin', cache: 'no-store',
                    headers: {'X-Requested-With': 'XMLHttpRequest'}, body: fields
                });
                const data = await response.json();
                if (!response.ok || !data.url) {
                    tab.close();
                    status.textContent = data.error || $t('Check the draft and try again.');
                    return;
                }
                const url = new URL(data.url);
                if (!['http:', 'https:'].includes(url.protocol) || !/^#kpl-(?:preview|fit)=[a-f0-9]{64}$/.test(url.hash)) {
                    throw new Error();
                }
                tab.location.replace(url.href);
                status.textContent = $t('Preview opened in a new tab. Live campaigns are unchanged.');
            } catch {
                tab.close();
                status.textContent = $t('The preview could not be opened. Refresh your session and try again.');
            } finally {
                button.disabled = fit.disabled = false;
            }
        }
        button?.addEventListener('click', preview);
        fit?.addEventListener('click', preview);
    };
});
