define(['mage/translate'], function ($t) {
    'use strict';
    const reasons = {
        matched: $t('Matches'), duplicate: $t('Duplicate label'), family: $t('Another campaign wins this family'),
        placement: $t('Placement already occupied'), surface_limit: $t('Surface label limit reached'),
        product_unavailable: $t('Product unavailable'), invalid_selection: $t('Variant unavailable'),
        store: $t('Outside store scope'), audience: $t('Outside customer group scope'),
        surface: $t('Outside placement scope'), before_start: $t('Campaign has not started'), ended: $t('Campaign ended'),
        selection_required: $t('Variant selection required'), excluded_sku: $t('SKU explicitly excluded'),
        product_target: $t('SKU or category does not match'), quote_context_required: $t('Verified quote-line facts required'),
        condition_unknown: $t('Condition could not be verified'), condition_failed: $t('Condition not met'),
        variable_unknown: $t('Label variable could not be resolved'), copy_missing: $t('Label text is empty'),
        price_hidden: $t('Price is not visible'), purchase_blocked: $t('Purchase is unavailable'),
        out_of_stock: $t('Unavailable to purchase'), stock_unknown: $t('Stock could not be verified'),
        price_unknown: $t('Comparable price could not be verified'), no_savings: $t('No verified saving'),
        minimum: $t('Saving below minimum'), offer_end_unknown: $t('Offer end could not be verified'),
        ending_threshold: $t('Offer ends outside the selected window'), in_stock: $t('In stock'),
        confirmation_required: $t('Exclusivity not confirmed'), new_dates: $t('Outside new-product dates'),
        stock_threshold: $t('Stock outside threshold'), restock_missing: $t('No verified recent restock'),
        signal_unavailable: $t('Ranking could not be verified'), signal_sample: $t('Too few observations'),
        signal_not_qualified: $t('Outside qualifying ranking')
    };
    return function (config, root) {
        const editor = root.closest('.kk-labels');
        const form = editor.querySelector('[data-kk-campaign]');
        const get = selector => root.querySelector(selector);
        const status = get('[data-variant-status]');
        const results = get('[data-variant-results]');
        const pages = get('[data-variant-pages]');
        const rows = get('[data-variant-rows]');
        const query = get('[data-variant-query]');
        const filter = get('[data-variant-filter]');
        let offset = 0, request = 0, last = null;
        function cell(row, value) {
            const node = document.createElement('td');
            node.textContent = value;
            row.appendChild(node);
            return node;
        }
        function invalidate() {
            request++;
            last = null;
            results.hidden = pages.hidden = true;
            status.textContent = $t('Inputs changed. Inspect variants again to refresh the table.');
        }
        editor.addEventListener('input', function (event) {
            if (!root.contains(event.target) && event.target.name && (last || request)) { invalidate(); }
        });
        editor.addEventListener('change', function (event) {
            if (!root.contains(event.target) && event.target.name && (last || request)) { invalidate(); }
        });
        query.addEventListener('input', invalidate);
        filter.addEventListener('change', invalidate);
        async function run(next) {
            const current = ++request;
            offset = next;
            const body = new FormData(form);
            editor.querySelectorAll('[data-kk-context] [name]').forEach(field => body.set(field.name, field.value));
            body.set('offset', String(offset));
            body.set('variant_query', query.value.trim());
            body.set('variant_filter', filter.value);
            status.textContent = $t('Inspecting variants…');
            results.hidden = pages.hidden = true;
            try {
                const response = await fetch(config.url, {method: 'POST', credentials: 'same-origin',
                    headers: {'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json'}, body: body});
                const data = await response.json();
                if (current !== request) { return; }
                if (!response.ok || data.error) { throw new Error(data.error || $t('Variant review failed.')); }
                last = data;
                rows.replaceChildren();
                data.rows.forEach(function (item) {
                    const tr = document.createElement('tr');
                    cell(tr, item.sku + (item.name ? ' · ' + item.name : ''));
                    const price = item.prices;
                    cell(tr, price ? price.currency + ' ' + Number(price.regular).toFixed(2) + ' / ' + Number(price.final).toFixed(2) : $t('Unavailable'));
                    cell(tr, item.before.join(' · ') || $t('None'));
                    const labels = cell(tr, item.after.join(' · ') || $t('None'));
                    item.campaigns.forEach(function (campaign) {
                        const link = document.createElement('a');
                        link.href = campaign.url;
                        link.target = '_blank';
                        link.rel = 'noopener noreferrer';
                        link.textContent = campaign.name;
                        labels.appendChild(link);
                    });
                    const decision = cell(tr, ({shown: $t('Shown'), suppressed: $t('Suppressed'), excluded: $t('Ineligible')})[item.status] || item.status);
                    const detail = document.createElement('small');
                    detail.textContent = reasons[item.reason] || String(item.reason || '').replaceAll('_', ' ');
                    decision.appendChild(detail);
                    rows.appendChild(tr);
                });
                results.hidden = data.rows.length === 0;
                pages.hidden = data.total <= data.page_size;
                get('[data-variant-prev]').disabled = offset === 0;
                get('[data-variant-next]').disabled = offset + data.rows.length >= data.total;
                get('[data-variant-page]').textContent = $t('%1–%2 of %3').replace('%1', String(offset + 1))
                    .replace('%2', String(offset + data.rows.length)).replace('%3', String(data.total));
                status.textContent = data.total ? $t('Showing decisions for %1.').replace('%1', data.parent)
                    : $t('No selectable variants match this search and filter.');
            } catch (error) {
                if (current === request) { status.textContent = error.message || $t('Variant review failed.'); }
            }
        }
        get('[data-variant-run]').addEventListener('click', () => run(0));
        get('[data-variant-prev]').addEventListener('click', () => { if (last) { run(Math.max(0, offset - last.page_size)); } });
        get('[data-variant-next]').addEventListener('click', () => { if (last) { run(offset + last.page_size); } });
    };
});
