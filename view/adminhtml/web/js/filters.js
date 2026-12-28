define(['mage/translate'], function ($t) {
    'use strict';

    return function (config, root) {
        const form = root.querySelector('[data-kk-filter]');
        const fields = ['q', 'status', 'store', 'conflict'];

        if (!form) {
            return;
        }
        const save = form.querySelector('[data-kk-save-filter]');
        const load = form.querySelector('[data-kk-load-filter]');
        const status = form.querySelector('[data-kk-filter-status]');
        const session = window.FORM_KEY || '';
        const key = 'kramkit.productlabels.filters.' + session;

        if (!session) {
            return;
        }
        const bulk = root.querySelector('[data-kk-bulk]');
        const dialog = root.querySelector('[data-kk-confirm]');
        if (bulk && dialog?.showModal) {
            bulk.hidden = false;
            dialog.querySelector('[data-kk-cancel]').addEventListener('click', () => dialog.close());
            bulk.addEventListener('click', function () {
                const selection = Array.from(root.querySelectorAll('input[data-kk-version]:checked'));
                const list = dialog.querySelector('[data-kk-selected]');
                const valid = selection.length > 0 && selection.every(item => Number(item.dataset.kkVersion) > 0);
                list.replaceChildren();
                for (const item of selection) {
                    const line = document.createElement('li');
                    const version = document.createElement('input');
                    version.type = 'hidden';
                    version.name = 'versions[' + item.value + ']';
                    version.value = item.dataset.kkVersion;
                    line.textContent = item.dataset.kkSummary;
                    line.append(version);
                    list.append(line);
                }
                dialog.querySelector('[name=form_key]').value = session;
                dialog.querySelector('[data-kk-invalid]').hidden = valid;
                dialog.querySelector('[type=submit]').disabled = !valid;
                dialog.showModal();
            });
        }
        try {
            save.hidden = false;
            load.hidden = !localStorage.getItem(key);
        } catch (error) {
            return;
        }

        save.addEventListener('click', function () {
            try {
                localStorage.setItem(key, JSON.stringify(Object.fromEntries(fields.map(name => [name, form.elements[name].value]))));
                load.hidden = false;
                status.textContent = $t('Filters saved in this browser.');
            } catch (error) {
                status.textContent = $t('This browser could not save the filters.');
            }
        });
        load.addEventListener('click', function () {
            try {
                const filter = JSON.parse(localStorage.getItem(key) || '{}');

                fields.forEach(name => { form.elements[name].value = filter[name] || ''; });
                form.requestSubmit();
            } catch (error) {
                status.textContent = $t('The saved filters could not be restored.');
            }
        });
    };
});
