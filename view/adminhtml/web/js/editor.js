define(['mage/translate', 'KramKit_ProductLabels/js/conditions', 'KramKit_ProductLabels/js/finalization'], function ($t, conditions, finalization) {
    'use strict';

    const statuses = {
        shown: $t('Shown'), suppressed: $t('Suppressed'), excluded: $t('Ineligible'),
        added: $t('Added'), removed: $t('Removed'), replaced: $t('Replaced'), unchanged: $t('Unchanged')
    };
    const reasons = {
        matched: $t('The campaign matches this product and context.'),
        duplicate: $t('Another label already displays equivalent wording.'),
        family: $t('Another campaign wins this family.'),
        placement: $t('Another label occupies this placement.'),
        surface_limit: $t('The surface has reached its label limit.'),
        product_unavailable: $t('The product is unavailable in this context.'),
        invalid_selection: $t('The selected variant is unavailable for this parent and store view.'),
        store: $t('This store view is outside the campaign scope.'),
        audience: $t('This customer group is outside the campaign scope.'),
        surface: $t('The campaign does not use this storefront surface.'),
        before_start: $t('The campaign has not started at this preview time.'),
        ended: $t('The campaign has ended at this preview time.'),
        selection_required: $t('Choose a variant to evaluate this campaign.'),
        excluded_sku: $t('The product or variant SKU is explicitly excluded.'),
        product_target: $t('The product does not match the selected SKUs or categories.'),
        quote_context_required: $t('The selected surface requires verified quote-line facts.'),
        condition_unknown: $t('A fact needed by an advanced condition could not be verified.'),
        condition_failed: $t('The product did not satisfy the advanced conditions.'),
        variable_unknown: $t('A variable in the wording could not be resolved.'),
        copy_missing: $t('The resolved label has no text.'),
        price_hidden: $t('Regular and final prices are unavailable to this audience.'),
        purchase_blocked: $t('This audience cannot purchase the product.'),
        out_of_stock: $t('The product is unavailable for purchase at quantity one.'),
        stock_unknown: $t('Fresh salability or stock evidence could not be verified.'),
        price_unknown: $t('Comparable regular and final prices could not be verified.'),
        no_savings: $t('There is no verified saving for this selection.'),
        minimum: $t('The verified saving is below the campaign minimum.'),
        offer_end_unknown: $t('A qualifying offer end could not be verified.'),
        ending_threshold: $t('The offer ends outside the configured time window.'),
        in_stock: $t('The product is in stock.'),
        confirmation_required: $t('Store exclusivity has not been confirmed.'),
        new_dates: $t('The product is outside its Magento new-product dates.'),
        stock_threshold: $t('Verified salable stock does not meet the low-stock threshold.'),
        restock_missing: $t('There is no verified restock within the selected time window.'),
        signal_unavailable: $t('The store does not have enough verified observations for this recipe.'),
        signal_sample: $t('The product has too few verified observations.'),
        signal_not_qualified: $t('The product is outside the qualifying ranking.')
    };
    const recipeFields = ['text', 'short_text', 'family', 'position', 'minimum', 'threshold'];

    function create(tag, content, className) {
        const node = document.createElement(tag);

        if (content !== undefined) {
            node.textContent = content;
        }
        if (className) {
            node.className = className;
        }
        return node;
    }

    function action(label, callback) {
        const button = create('button', label, 'action-tertiary');

        button.type = 'button';
        button.addEventListener('click', callback);
        return button;
    }

    function post(url, data, signal) {
        return fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json'},
            body: data,
            signal: signal
        }).then(async function (response) {
            let payload;
            try {
                payload = await response.json();
            } catch (error) {
                throw new Error($t('The server did not return a review result. Reload the page if your session expired.'));
            }
            if (!response.ok || payload.error) {
                throw new Error(payload.error || $t('The request could not be completed.'));
            }
            return payload;
        });
    }

    function reason(row) {
        return reasons[row.reason] || String(row.reason || '').replaceAll('_', ' ');
    }

    function currencyName(context) {
        return context.currency ? ' · ' + context.currency : '';
    }

    function csvCell(value) {
        let text = String(value ?? '');

        if (/^[\s\p{Cc}]*[=+\-@]/u.test(text) || /^[\t\r\n]/.test(text)) {
            text = "'" + text;
        }
        return '"' + text.replaceAll('"', '""') + '"';
    }

    function csv(rows) {
        const header = ['sku', 'name', 'live', 'draft', 'change', 'decision', 'reason', 'winner', 'winner_priority', 'currency', 'regular', 'final'];
        const values = rows.map(row => [row.sku, row.name, row.before, row.after, row.change, row.status,
            row.reason, row.winner_name || row.winner, row.winner_priority,
            row.prices?.currency, row.prices?.regular, row.prices?.final]);

        return [header, ...values].map(row => row.map(csvCell).join(',')).join('\r\n') + '\r\n';
    }

    function luminance(color) {
        return [1, 3, 5].map(function (offset) {
            const value = parseInt(color.slice(offset, offset + 2), 16) / 255;

            return value <= 0.04045 ? value / 12.92 : ((value + 0.055) / 1.055) ** 2.4;
        }).reduce((sum, channel, index) => sum + channel * [0.2126, 0.7152, 0.0722][index], 0);
    }

    return function (config, root) {
        const form = root.querySelector('[data-kk-campaign]');
        const field = name => form.elements.namedItem('campaign[' + name + ']');
        const find = selector => root.querySelector(selector);
        const all = selector => Array.from(root.querySelectorAll(selector));
        const reviewButton = find('[data-kk-review]');
        const report = find('[data-kk-report]');
        const reviewStatus = find('[data-kk-review-status]');
        const reviewLabel = reviewButton?.textContent.trim();
        const cancelButton = reviewButton && action($t('Cancel review'), cancelReview);
        const reasonTotals = reviewButton && create('details');
        const reasonTotalsList = reviewButton && create('ul');
        const forecast = find('[data-kk-card]');
        const reasonFilter = find('[data-kk-reason]');
        const changeFilter = find('[data-kk-change]');
        const conflicts = find('[data-kk-conflicts]');
        const contexts = all('[data-kk-context] [name]');
        const snapshots = new Map();
        const widthControl = find('[data-kk-width]');
        const publicationActions = find('[data-kk-publication-actions]');
        let publication;
        let reviewToken = '';
        let initial;
        let previous;
        let activeRequest;
        let backgroundJob;
        let latestJob;
        let result;
        let onlyConflicts = false;
        let selectedRow;
        let side = 'after';
        let previousRecipe = field('recipe').value;
        const journal = [];

        function capture() {
            return Array.from(new FormData(form)).filter(([name]) => name.startsWith('campaign['));
        }

        function assign(values) {
            const dictionary = new Map();

            values.forEach(function ([name, value]) {
                const list = dictionary.get(name) || [];

                list.push(value);
                dictionary.set(name, list);
            });
            Array.from(form.elements).filter(item => item.name.startsWith('campaign[')).forEach(function (item) {
                const valuesForField = dictionary.get(item.name) || [];

                if (item.type === 'checkbox') {
                    item.checked = valuesForField.includes(item.value);
                } else if (item.multiple) {
                    Array.from(item.options).forEach(option => { option.selected = valuesForField.includes(option.value); });
                } else if (valuesForField.length) {
                    item.value = valuesForField[0];
                }
            });
            previousRecipe = field('recipe').value;
            field('conditions').dispatchEvent(new Event('change'));
        }

        function unlock(value) {
            if (!publicationActions) {
                return;
            }
            const checks = value ? Array.from(snapshots.values()).map(entry => entry.ticket).filter(Boolean) : [];
            reviewToken = checks.length ? Array.from(new Set([value, ...checks])).join('.') : value || '';
            const status = find('[data-kk-checks]');
            status.textContent = value ? $t('Campaign-wide contexts to recheck before approval or publication: %1.')
                .replace('%1', String(reviewToken.split('.').length)) : '';
            publication?.sync();
        }

        function invalidate(message) {
            const hadReview = Boolean(result || activeRequest);

            activeRequest?.abort();
            activeRequest = null;
            if (backgroundJob) {
                requestJob(backgroundJob, 'cancel').catch(() => {});
                backgroundJob = null;
            }
            result = null;
            unlock('');
            if (report) {
                report.hidden = true;
                reviewButton.disabled = false;
                reviewButton.textContent = reviewLabel;
                cancelButton.hidden = true;
                reasonTotals.hidden = true;
                reviewStatus.textContent = hadReview ? message : '';
            }
        }

        function updateFields() {
            const code = field('recipe').value;
            const recipe = config.recipes[code];
            const scope = field('all_products').checked;
            const confirmation = form.elements.namedItem('confirm_scope');
            const stores = Array.from(form.elements.namedItem('campaign[stores][]').selectedOptions, item => item.value);
            const background = field('color').value;
            const foreground = field('foreground').value;
            const contrastStatus = find('[data-kk-contrast]');
            const rule = find('[data-kk-rule-summary]');
            const groups = form.elements.namedItem('campaign[groups][]').selectedOptions.length;
            const skuCount = field('skus').value.split(/\r?\n/).filter(item => item.trim()).length;
            const categoryCount = field('categories').value.split(/\r?\n/).filter(item => item.trim()).length;
            const targetText = scope ? $t('all products') : $t('%1 assigned SKUs or %2 categories')
                .replace('%1', skuCount).replace('%2', categoryCount);
            const groupText = groups ? $t('%1 customer groups').replace('%1', groups) : $t('all customer groups');
            const minimum = code === 'sale' || code === 'amount' ? ' ' + $t('Minimum verified saving: %1.')
                .replace('%1', field('minimum').value + (code === 'sale' ? '%' : '')) : '';

            rule.textContent = $t('Evaluate %1 in %2 store views for %3.')
                .replace('%1', targetText).replace('%2', stores.length).replace('%3', groupText) + minimum;

            if (recipe) {
                find('[data-kk-evidence]').textContent = recipe[1];
            }

            all('[data-kk-for]').forEach(element => { element.hidden = !element.dataset.kkFor.split(' ').includes(code); });
            find('[data-kk-minimum-unit]').textContent = code === 'amount'
                ? $t('In the store currency') : $t('Percent of the comparable regular price');
            find('[data-kk-threshold-unit]').textContent = {
                low_stock: $t('Salable units'), back_in_stock: $t('Days since restock'), ending: $t('Hours before verified offer end'),
                bestseller: $t('Minimum qualifying orders'), trending: $t('Minimum qualifying recent orders'),
                top_rated: $t('Minimum approved review observations')
            }[code] || '';
            const countThreshold = ['bestseller', 'trending', 'top_rated'].includes(code);

            field('threshold').min = countThreshold ? '1' : '0';
            field('threshold').step = countThreshold ? '1' : 'any';

            find('[data-kk-scope]').hidden = !scope;
            confirmation.required = scope;
            if (!scope) {
                confirmation.checked = false;
            }
            all('[data-kk-translation]').forEach(function (element) {
                element.hidden = !stores.includes(element.dataset.kkTranslation);
                element.disabled = element.hidden;
            });

            if (/^#[a-f\d]{6}$/i.test(background) && /^#[a-f\d]{6}$/i.test(foreground)) {
                const values = [luminance(background), luminance(foreground)].sort((a, b) => b - a);
                const contrast = (values[0] + 0.05) / (values[1] + 0.05);

                contrastStatus.textContent = $t('Text contrast: %1:1.').replace('%1', contrast.toFixed(2))
                    + (contrast < 4.5 ? ' ' + $t('Increase the contrast for normal-size text.') : '');
                contrastStatus.classList.toggle('kk-warning-text', contrast < 4.5);
            } else {
                contrastStatus.textContent = '';
            }
        }

        const session = form.elements.namedItem('form_key').value;
        const versionField = form.elements.namedItem('version');
        const recoveryKey = 'kramkit.productlabels.draft.' + session + '.' + form.elements.namedItem('id').value;
        const previousRecoveryKey = recoveryKey + '.' + versionField.value;
        const recovery = find('[data-kk-recovery]');

        function readRecovery() {
            try {
                const saved = JSON.parse(sessionStorage.getItem(recoveryKey) || 'null');
                if (Array.isArray(saved?.fields) && /^\d+$/.test(saved.version)) {
                    return saved;
                }
                const previousFields = JSON.parse(sessionStorage.getItem(previousRecoveryKey) || 'null');

                return Array.isArray(previousFields) ? {fields: previousFields, version: versionField.value} : null;
            } catch (error) {
                return null;
            }
        }

        function writeRecovery(value) {
            try {
                if (value) {
                    sessionStorage.setItem(recoveryKey, JSON.stringify({fields: value, version: versionField.value}));
                } else {
                    sessionStorage.removeItem(recoveryKey);
                }
                sessionStorage.removeItem(previousRecoveryKey);
                return true;
            } catch (error) {
                return false;
            }
        }

        function hasDraftEdits(current) {
            return (config.hasDraft && !config.sameDraft) || JSON.stringify(current) !== JSON.stringify(initial);
        }

        function preserveDraft() {
            const current = capture();

            return !hasDraftEdits(current) || writeRecovery(current)
                || window.confirm($t('This browser could not keep a recovery copy of your unsaved changes. Continue anyway?'));
        }

        function storeChange() {
            const current = capture();

            if (JSON.stringify(current) !== JSON.stringify(previous)) {
                journal.push(previous);
                if (journal.length > 30) {
                    journal.shift();
                }
                previous = current;
            }
            const undo = find('[data-kk-undo]');

            if (undo) {
                undo.disabled = journal.length === 0;
            }
            writeRecovery(hasDraftEdits(current) ? current : null);
        }

        function markEdited() {
            updateFields();
            snapshots.clear();
            if (reviewButton) {
                renderHistory();
            }
            invalidate($t('Campaign settings changed. Review the new draft to update the comparison.'));
            const current = capture();
            writeRecovery(hasDraftEdits(current) ? current : null);
        }

        function setRecipe() {
            const recipe = config.recipes[field('recipe').value];

            if (!recipe) {
                return;
            }
            recipeFields.forEach(function (name, index) {
                field(name).value = recipe[index + 2];
            });
            markEdited();
            storeChange();
        }

        function reviewInputs() {
            return contexts.map(element => element.value.trim());
        }

        function contextLabel() {
            const namedInputs = ['store', 'group', 'surface'].map(name =>
                find('[name="preview[' + name + ']"]').selectedOptions[0]?.textContent.trim() || '');
            return namedInputs.join(' · ');
        }

        function renderHistory(activeKey) {
            const rows = find('[data-kk-context-rows]');
            rows.replaceChildren();
            Array.from(snapshots.entries()).reverse().forEach(function ([key, entry]) {
                const row = create('tr');
                const context = create('th');
                const select = action(entry.label, function () {
                    invalidate('');
                    contexts.forEach((element, index) => { element.value = entry.inputs[index]; });
                    display(entry.data, entry.focus, true);
                    renderHistory(key);
                    reviewStatus.setAttribute('tabindex', '-1');
                    reviewStatus.focus();
                });

                context.scope = 'row';
                select.setAttribute('aria-pressed', String(activeKey === key));
                context.append(select, create('small', entry.scope, 'kk-muted'));
                if (entry.ticket) {
                    context.append(create('small', $t('Included in the final check'), 'kk-muted'));
                }
                const forget = action($t('Remove'), function () {
                    snapshots.delete(key);
                    unlock('');
                    reviewStatus.textContent = $t('Context removed. Run Review changes to confirm the remaining selection.');
                    renderHistory();
                    reviewButton.focus();
                });
                forget.setAttribute('aria-label', $t('Remove %1 from this comparison').replace('%1', entry.label));
                row.append(context, ...['shown', 'suppressed', 'replaced'].map(metric =>
                    create('td', Number(entry.data[metric]).toLocaleString())));
                const actions = create('td');
                actions.append(forget);
                row.append(actions);
                rows.append(row);
            });
            find('[data-kk-context-history]').hidden = snapshots.size === 0;
        }

        function remember(data, focus, inputs, verified) {
            const key = JSON.stringify(inputs);
            const {token, ...snapshot} = data;
            const time = new Date(data.context.time * 1000).toISOString().replace('T', ' ').replace('.000Z', ' UTC');
            const sample = inputs.slice(-3).filter(Boolean).join(', ').replace(/\s+/g, ' ');
            const scope = $t('%1 selections · %2').replace('%1', Number(data.total).toLocaleString()).replace('%2', time)
                + (sample ? ' · ' + sample.slice(0, 140) : '');

            snapshots.delete(key);
            snapshots.set(key, {inputs, data: snapshot, focus, label: contextLabel(), scope, ticket: verified ? token : ''});
            if (snapshots.size > 4) {
                snapshots.delete(snapshots.keys().next().value);
            }
            renderHistory(key);
        }

        function setFilters(focus) {
            reasonFilter.replaceChildren(new Option($t('Any reason'), ''));
            Object.keys(result.reasons).forEach(code => reasonFilter.append(new Option(reason({reason: code}), code)));
            changeFilter.replaceChildren(new Option($t('Any change'), ''));
            ['added', 'removed', 'replaced', 'unchanged'].filter(code => result[code]).forEach(code =>
                changeFilter.append(new Option(statuses[code], code)));
            reasonFilter.value = focus.reason;
            changeFilter.value = focus.change;
            onlyConflicts = focus.status === 'suppressed';
            conflicts.setAttribute('aria-pressed', String(onlyConflicts));
        }

        function getFocus() {
            return {reason: reasonFilter.value, change: changeFilter.value, status: onlyConflicts ? 'suppressed' : ''};
        }

        function setRequestFocus(data, focus) {
            Object.entries(focus).forEach(([key, value]) => data.set('focus[' + key + ']', value));
        }

        function renderCard() {
            forecast.replaceChildren();
            if (!selectedRow) {
                return;
            }
            const width = widthControl.value;
            const labels = selectedRow[side + '_labels'] || (selectedRow[side] ? [{text: selectedRow[side]}] : []);

            forecast.className = 'kk-preview-card kk-preview-card--' + width;
            forecast.append(create('strong', selectedRow.name || selectedRow.sku), create('small', selectedRow.sku));
            if (!labels.length) {
                forecast.append(create('span', $t('No visible label'), 'kk-muted'));
                return;
            }
            labels.forEach(function (label) {
                const style = ['pill', 'rectangle', 'outline', 'ribbon', 'round', 'compact'].includes(label.style) ? label.style : 'pill';
                const text = Number(width) <= 160 && label.short_text ? label.short_text : label.text;
                const badge = create('span', text, 'kk-preview-badge kk-preview-badge--' + style);

                if (/^#[a-f\d]{6}$/i.test(label.color)) {
                    badge.style.setProperty('--kk-badge-bg', label.color);
                }
                if (/^#[a-f\d]{6}$/i.test(label.foreground)) {
                    badge.style.setProperty('--kk-badge-fg', label.foreground);
                }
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
                if (label.image) {
                    try {
                        const url = new URL(label.image, window.location.href);

                        if (['https:', 'http:'].includes(url.protocol)
                            && /\/kramkit\/productlabels\/[a-f0-9]{32}\.(png|jpg|webp)$/.test(url.pathname)) {
                            const image = create('img');

                            image.src = url.href;
                            image.alt = '';
                            image.width = 20;
                            image.height = 20;
                            badge.prepend(image);
                        }
                    } catch (error) {
                        // The preview still has meaningful label text when a media URL is unavailable.
                    }
                }
                forecast.append(badge);
                if (label.detail) {
                    forecast.append(create('small', label.detail));
                }
            });
        }

        function showProduct(row) {
            selectedRow = row;
            renderCard();
            all('[data-kk-sample]').forEach(function (button) {
                button.setAttribute('aria-pressed', String(button.dataset.kkSample === row.id + '/' + row.selected));
            });
        }

        function proposePriority(row) {
            const priority = Number(row.winner_priority) - 1;

            if (!Number.isInteger(priority) || priority < -1000000) {
                return;
            }
            field('priority').value = String(priority);
            markEdited();
            storeChange();
            runReview(0);
        }

        function renderRows() {
            const rows = result.rows;
            const tbody = find('[data-kk-rows]');

            tbody.replaceChildren();
            rows.forEach(function (row) {
                const tr = create('tr');
                const product = create('th');
                const change = create('td');
                const decision = create('td');
                const productButton = action(row.name || row.sku, () => showProduct(row));

                productButton.dataset.kkSample = row.id + '/' + row.selected;
                productButton.setAttribute('aria-pressed', 'false');
                product.scope = 'row';
                if (row.thumbnail && /^https?:\/\//i.test(row.thumbnail)) {
                    const thumb = document.createElement('img');
                    thumb.alt = '';
                    thumb.width = thumb.height = 48;
                    thumb.loading = 'lazy';
                    thumb.className = 'kk-sample-image';
                    thumb.addEventListener('error', () => thumb.remove(), {once: true});
                    thumb.src = row.thumbnail;
                    product.append(thumb);
                }
                product.append(productButton, create('small', row.sku, 'kk-muted'));
                change.append(create('strong', statuses[row.change] || row.change),
                    create('small', $t('Live: %1').replace('%1', row.before || $t('No label'))),
                    create('small', $t('Draft: %1').replace('%1', row.after || $t('No label'))));
                decision.append(create('strong', statuses[row.status] || row.status), create('small', reason(row)));
                if (row.prices) {
                    product.append(create('small', $t('Regular %1 · Final %2 (%3)')
                        .replace('%1', row.prices.regular.toFixed(2)).replace('%2', row.prices.final.toFixed(2))
                        .replace('%3', row.prices.currency)));
                }
                if (row.winner) {
                    const winner = row.winner_name || '#' + row.winner;

                    const winnerLink = create('a', winner);
                    winnerLink.href = row.winner_url;
                    const winnerLine = create('small', $t('Winning campaign'));
                    winnerLine.append(' ', winnerLink);
                    decision.append(winnerLine);
                    if (row.winner_priority !== undefined && row.winner_priority !== null) {
                        decision.append(create('small', $t('Winning priority: %1').replace('%1', row.winner_priority)));
                        if (Number(row.winner_priority) > -1000000) {
                            decision.append(action($t('Try a higher priority'), () => proposePriority(row)));
                        }
                    }
                }
                tr.append(product, change, decision);
                tbody.append(tr);
            });
            if (!rows.length) {
                const tr = create('tr');
                const td = create('td', $t('No products match these review filters.'));

                td.colSpan = 3;
                tr.append(td);
                tbody.append(tr);
                selectedRow = null;
                renderCard();
                return;
            }

            showProduct(rows.find(row => selectedRow && row.id === selectedRow.id && row.selected === selectedRow.selected) || rows[0]);
        }

        function display(data, focus, restored = false) {
            result = data;
            const metrics = find('[data-kk-metrics]');
            const total = Number(data.total);
            const labels = {added: $t('Added'), removed: $t('Removed'), replaced: $t('Replaced'),
                unchanged: $t('Unchanged'), eligible: $t('Eligible'), shown: $t('Shown'), suppressed: $t('Suppressed'),
                products: $t('Catalog products'), variants: $t('Unique variants')};

            metrics.replaceChildren();
            Object.entries(labels).forEach(function ([key, label]) {
                const tile = create('div');

                tile.append(create('dt', label), create('dd', Number(data[key]).toLocaleString()));
                metrics.append(tile);
            });
            const coverage = total > 0 && Number(data.shown) / total > 0.6 && data.context.surface === 'list';
            const density = coverage
                ? ' ' + $t('This campaign is visible on %1 of %2 evaluated selections.').replace('%1', data.shown).replace('%2', total)
                : '';
            const snapshot = data.snapshot_at ? ' ' + $t('Catalog scan started at %1 UTC.')
                .replace('%1', data.snapshot_at.replace('T', ' ').replace('+00:00', '')) : '';

            reviewStatus.textContent = contextLabel() + ' · ' + $t('%1 selections evaluated · %2 UTC · %3')
                .replace('%1', total.toLocaleString())
                .replace('%2', data.checked_at.replace('T', ' ').replace('+00:00', ''))
                .replace('%3', new Date(data.context.time * 1000).toISOString().replace('T', ' ').replace('.000Z', ' UTC'))
                + currencyName(data.context) + density + snapshot
                + (data.late ? ' ' + $t('This comparison took at least five minutes.') : '');
            const expired = data.job && data.job !== latestJob;
            if (restored) {
                reviewStatus.textContent += ' ' + (expired
                    ? $t('This snapshot shows the saved page. Run Review changes to load a new full report.')
                    : $t('Saved snapshot. Run Review changes to refresh the comparison.'));
            }
            reasonTotalsList.replaceChildren(...Object.entries(data.reasons).map(function ([code, count]) {
                const item = create('li');
                const name = $t('%1 (%2)').replace('%1', reason({reason: code})).replace('%2', count.toLocaleString());

                item.append(expired ? name : action(name, function () {
                    reasonFilter.value = code;
                    focusResults();
                }));
                return item;
            }));
            Object.entries(data.categories || {}).forEach(([id, category]) => {
                if (category.total > 0 && category.shown / category.total > 0.6) {
                    reasonTotalsList.append(create('li',
                        $t('Category %1 · %2 of %3 visible products carry this label before option selection. Check density.')
                            .replace('%1', id).replace('%2', category.shown).replace('%3', category.total)));
                }
            });
            reasonTotals.hidden = !reasonTotalsList.children.length;
            setFilters(focus);
            renderRows();
            find('[data-kk-prev]').disabled = expired || data.offset === 0;
            find('[data-kk-next]').disabled = expired || !data.truncated;
            find('[data-kk-clear-focus]').disabled = expired || !Object.values(focus).some(Boolean);
            conflicts.disabled = expired || !data.suppressed;
            reasonFilter.disabled = changeFilter.disabled = Boolean(expired);
            find('[data-kk-focus-status]').textContent = $t('%1 matching decisions · %2 on this page')
                .replace('%1', Number(data.filtered_total ?? data.total).toLocaleString())
                .replace('%2', data.rows.length.toLocaleString());
            report.hidden = false;
        }

        function requestJob(job, operation, offset = 0, signal, focus = {}) {
            const data = new FormData();

            data.set('form_key', session);
            data.set('id', form.elements.namedItem('id')?.value || '0');
            data.set('review_job', job);
            data.set('review_operation', operation);
            data.set('offset', String(offset));
            setRequestFocus(data, focus);
            return post(reviewButton.dataset.url, data, signal);
        }

        function inProgress(response) {
            return response.job_status === 'queued' || response.job_status === 'running';
        }

        async function cancelReview() {
            const job = backgroundJob;

            if (!job) {
                return;
            }
            activeRequest?.abort();
            const request = new AbortController();

            activeRequest = request;
            cancelButton.disabled = true;
            reviewStatus.textContent = $t('Cancelling the background comparison…');
            try {
                const response = await requestJob(job, 'cancel', 0, request.signal);

                if (activeRequest !== request) {
                    return;
                }
                if (response.job_status === 'complete') {
                    runReview(0, job);
                    return;
                }
                reviewStatus.textContent = $t('The background comparison was cancelled.');
            } catch (error) {
                if (activeRequest === request) {
                    reviewStatus.textContent = error.message;
                }
            } finally {
                cancelButton.disabled = false;
                if (activeRequest === request) {
                    activeRequest = null;
                    backgroundJob = null;
                    cancelButton.hidden = true;
                    reviewButton.disabled = false;
                    reviewButton.textContent = $t('Restart review');
                }
            }
        }

        async function runReview(offset, job, preserveFocus = false) {
            if (!reviewButton) {
                return;
            }
            activeRequest?.abort();
            const request = new AbortController();
            const data = new FormData(form);
            const scope = contexts.some(element => ['preview[skus]', 'preview[parent]', 'preview[child]'].includes(element.name)
                && element.value.trim());
            const isSavedDraft = config.hasDraft && config.sameDraft && JSON.stringify(capture()) === JSON.stringify(initial);
            const focus = preserveFocus ? getFocus() : {reason: '', change: '', status: ''};
            const inputs = reviewInputs();
            const canUnlock = !preserveFocus || Boolean(reviewToken);

            activeRequest = request;
            contexts.forEach(element => data.set(element.name, element.value));
            setRequestFocus(data, focus);
            data.set('offset', String(offset));
            report.hidden = true;
            reasonTotals.hidden = true;
            reviewStatus.textContent = $t('Comparing the live campaign and proposed draft…');
            reviewButton.disabled = true;
            reviewButton.textContent = reviewLabel;
            unlock('');
            try {
                let response = job
                    ? await requestJob(job, 'status', offset, request.signal, focus)
                    : await post(reviewButton.dataset.url, data);

                if (activeRequest !== request) {
                    if (!job && inProgress(response)) {
                        requestJob(response.job, 'cancel').catch(() => {});
                    }
                    return;
                }
                while (inProgress(response)) {
                    latestJob = response.job;
                    backgroundJob = response.job;
                    cancelButton.hidden = false;
                    const progress = response.job_status === 'queued'
                        ? $t('The comparison is queued.')
                        : $t('Compared %1 of approximately %2 catalog products.').replace('%1', response.scanned.toLocaleString())
                            .replace('%2', response.workload.toLocaleString());

                    reviewStatus.textContent = progress + (response.late ? ' ' + $t('This comparison is taking longer than five minutes.') : '');
                    await new Promise(resolve => window.setTimeout(resolve, 3000));
                    if (activeRequest !== request) {
                        return;
                    }
                    response = await requestJob(backgroundJob, 'status', offset, request.signal, focus);
                }
                if (activeRequest !== request) {
                    return;
                }
                const messages = {
                    cancelled: $t('The background comparison was cancelled.'),
                    failed: $t('The background comparison could not finish. Restart the review to try again.'),
                    stale: $t('The campaign changed. Reload it and start a new review.')
                };
                if (messages[response.job_status]) {
                    throw new Error(messages[response.job_status]);
                }
                display(response, focus);
                remember(response, focus, inputs, isSavedDraft && !scope);
                if (canUnlock && isSavedDraft && !scope && response.token) {
                    unlock(response.token);
                }
            } catch (error) {
                if (activeRequest === request) {
                    reviewStatus.textContent = error.message;
                    if (backgroundJob || job) {
                        reviewButton.textContent = $t('Restart review');
                    }
                }
            } finally {
                if (activeRequest === request) {
                    activeRequest = null;
                    backgroundJob = null;
                    cancelButton.hidden = true;
                    reviewButton.disabled = false;
                }
            }
        }

        function focusResults(offset = 0) {
            if (result && (!result.job || result.job === latestJob)) {
                runReview(offset, result.job, true);
            }
        }

        conditions(find('[data-kk-condition-builder]'), field('conditions'));
        updateFields();
        initial = capture();
        previous = initial;
        form.addEventListener('input', function (event) {
            if (event.target.name.startsWith('campaign[')) {
                if (event.target === field('recipe')) {
                    const oldDefaults = config.recipes[previousRecipe];
                    const newDefaults = config.recipes[field('recipe').value];

                    if (!config.hasDraft && oldDefaults && newDefaults
                        && recipeFields.every((name, index) => field(name).value === oldDefaults[index + 2])) {
                        recipeFields.forEach((name, index) => { field(name).value = newDefaults[index + 2]; });
                    }
                    previousRecipe = field('recipe').value;
                }
                markEdited();
            }
        });
        form.addEventListener('change', function (event) {
            if (event.target.name.startsWith('campaign[')) {
                storeChange();
            }
        });
        form.addEventListener('submit', () => writeRecovery(null));
        find('[data-kk-server-error]')?.focus();

        const useLatest = find('[data-kk-use-latest]');
        if (useLatest) {
            useLatest.addEventListener('change', function () {
                versionField.value = useLatest.checked ? useLatest.dataset.version : versionField.defaultValue;
                writeRecovery(capture());
            });
        }
        const undo = find('[data-kk-undo]');
        if (undo) {
            undo.hidden = false;
            undo.disabled = true;
            undo.addEventListener('click', function () {
                const state = journal.pop();

                if (state) {
                    assign(state);
                    previous = capture();
                    markEdited();
                    undo.disabled = journal.length === 0;
                }
            });
        }
        const defaultButton = find('[data-kk-recipe-defaults]');

        defaultButton.hidden = form.querySelector('fieldset').disabled;
        defaultButton.addEventListener('click', setRecipe);

        const savedRecovery = readRecovery();
        if (savedRecovery && !form.querySelector('fieldset').disabled) {
            if (savedRecovery.version !== versionField.value) {
                find('[data-kk-recovery-status]').textContent = $t('This recovery copy is based on an earlier version. Recover your changes and save the draft to compare them with the latest version.');
            }
            recovery.hidden = false;
        }
        find('[data-kk-recover]').addEventListener('click', function () {
            const saved = readRecovery();

            if (saved) {
                if (useLatest) {
                    useLatest.checked = false;
                }
                versionField.value = saved.version;
                assign(saved.fields);
                markEdited();
                storeChange();
            }
            recovery.hidden = true;
        });
        find('[data-kk-discard]').addEventListener('click', function () {
            writeRecovery(null);
            recovery.hidden = true;
        });

        if (reviewButton) {
            reviewButton.hidden = false;
            cancelButton.hidden = true;
            reviewButton.after(cancelButton);
            reasonTotals.append(create('summary', $t('Decision reasons across the comparison')), reasonTotalsList);
            reasonTotals.hidden = true;
            reviewStatus.after(reasonTotals);
            reviewButton.addEventListener('click', () => runReview(0));
            contexts.forEach(element => element.addEventListener('input', function () {
                invalidate($t('Preview context changed. Review again to update the comparison.'));
                renderHistory();
            }));
            all('[data-kk-preview]').forEach(button => button.addEventListener('click', function () {
                side = button.dataset.kkPreview;
                all('[data-kk-preview]').forEach(item => item.setAttribute('aria-pressed', String(item === button)));
                renderCard();
            }));
            widthControl.addEventListener('change', renderCard);
            reasonFilter.addEventListener('change', () => focusResults());
            changeFilter.addEventListener('change', () => focusResults());
            conflicts.addEventListener('click', function () {
                onlyConflicts = !onlyConflicts;
                reasonFilter.value = changeFilter.value = '';
                focusResults();
            });
            find('[data-kk-clear-focus]').addEventListener('click', function () {
                onlyConflicts = false;
                reasonFilter.value = changeFilter.value = '';
                focusResults();
            });
            find('[data-kk-prev]').addEventListener('click', () => focusResults(Math.max(0, result.offset - 24)));
            find('[data-kk-next]').addEventListener('click', () => focusResults(result.offset + 24));
            find('[data-kk-review-export]').addEventListener('click', function () {
                const download = create('a');
                const url = URL.createObjectURL(new Blob([csv(result.rows)], {type: 'text/csv;charset=utf-8'}));

                download.href = url;
                download.download = 'product-label-review.csv';
                download.click();
                window.setTimeout(() => URL.revokeObjectURL(url), 1000);
            });
        }

        if (publicationActions) {
            publication = finalization(find('[data-kk-finalization]'), publicationActions, {
                ticket: () => reviewToken,
                reviewAgain: function () {
                    snapshots.forEach(entry => { entry.ticket = ''; });
                    if (reviewButton) {
                        renderHistory();
                    }
                    unlock('');
                },
                refresh: function () {
                    if (preserveDraft()) {
                        window.location.reload();
                    }
                }
            });
        }

        all('[data-kk-transition]').forEach(transition => transition.addEventListener('submit', function (event) {
            const submitter = event.submitter;
            const question = submitter?.dataset.kkConfirm;

            if (submitter?.matches('[data-kk-needs-review]')) {
                event.preventDefault();
                publication?.start(submitter);
            } else if (!submitter || (question && !window.confirm(question)) || !preserveDraft()) {
                event.preventDefault();
            }
        }));

        const upload = find('[data-kk-upload]');
        if (upload) {
            upload.hidden = false;
            const input = find('[data-kk-file]');
            const button = find('[data-kk-upload-button]');
            const status = find('[data-kk-upload-result]');

            button.addEventListener('click', async function () {
                if (!input.files.length) {
                    status.textContent = $t('Choose a supported image file.');
                    input.focus();
                    return;
                }

                const data = new FormData();

                data.set('asset', input.files[0]);
                data.set('form_key', session);
                button.disabled = true;
                status.textContent = $t('Validating and uploading the image…');
                try {
                    const output = await post(button.dataset.url, data);

                    field('image').value = output.path;
                    status.textContent = $t('Image uploaded. Save the draft to keep this image.');
                    markEdited();
                    storeChange();
                } catch (error) {
                    status.textContent = error.message;
                } finally {
                    button.disabled = false;
                }
            });
            find('[data-kk-remove-image]').addEventListener('click', function () {
                field('image').value = '';
                status.textContent = $t('Image removed from the draft form.');
                markEdited();
                storeChange();
            });
        }
    };
});
