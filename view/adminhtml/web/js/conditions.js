define(['mage/translate'], function ($t) {
    'use strict';

    const fields = {
        sku: $t('SKU'), type: $t('Product type'), attribute_set: $t('Attribute set ID'),
        category: $t('Category ID'), regular_price: $t('Regular price'), final_price: $t('Final price'),
        discount_percent: $t('Discount percent'), discount_amount: $t('Discount amount'),
        stock_status: $t('Stock status'), stock_qty: $t('Salable quantity'), attribute: $t('Product attribute')
    };
    const operators = {
        eq: $t('Equals'), neq: $t('Does not equal'), in: $t('Is one of'), not_in: $t('Is none of'),
        gt: $t('Greater than'), gte: $t('At least'), lt: $t('Less than'), lte: $t('At most'),
        contains: $t('Contains text'), exists: $t('Has a value'), missing: $t('Has no value')
    };
    const groups = {all: $t('Match all'), any: $t('Match any'), none: $t('Match none')};
    const numericFields = ['attribute_set', 'category', 'regular_price', 'final_price',
        'discount_percent', 'discount_amount', 'stock_qty'];

    function select(options, value) {
        const element = document.createElement('select');

        element.className = 'admin__control-select';
        Object.entries(options).forEach(function ([key, name]) {
            const option = document.createElement('option');

            option.value = key;
            option.textContent = name;
            element.append(option);
        });
        element.value = value;
        return element;
    }

    function input(value, placeholder) {
        const element = document.createElement('input');

        element.className = 'admin__control-text';
        element.value = value;
        element.placeholder = placeholder || '';
        return element;
    }

    function label(name, element) {
        const wrapper = document.createElement('label');

        wrapper.append(document.createTextNode(name), element);
        return wrapper;
    }

    function button(name, action) {
        const element = document.createElement('button');

        element.type = 'button';
        element.className = 'action-tertiary';
        element.textContent = name;
        element.addEventListener('click', action);
        return element;
    }

    function convert(value, kind) {
        if (kind === 'number' && value !== '' && Number.isFinite(Number(value))) {
            return Number(value);
        }
        if (kind === 'boolean' && (value === 'true' || value === 'false')) {
            return value === 'true';
        }
        return value;
    }

    return function (host, source) {
        let tree;

        function sync() {
            source.value = tree ? JSON.stringify(tree, null, 2) : '';
            source.dispatchEvent(new Event('input', {bubbles: true}));
        }

        function parse() {
            try {
                const value = source.value.trim() ? JSON.parse(source.value) : null;

                tree = !value || Object.keys(value).length === 0 ? null : value;
            } catch (error) {
                tree = undefined;
            }
            render();
        }

        function leaf(node) {
            const row = document.createElement('div');
            const fieldKey = String(node.field).startsWith('attribute:') ? 'attribute' : node.field;
            const field = select(fields, fieldKey);
            const attribute = input(fieldKey === 'attribute' ? node.field.slice(10) : '', 'attribute_code');
            const operator = select(operators, node.op);
            const sample = Array.isArray(node.value) ? node.value[0] : node.value;
            const kind = select({text: $t('Text'), number: $t('Number'), boolean: $t('True or false')},
                typeof sample === 'number' ? 'number' : (typeof sample === 'boolean' ? 'boolean' : 'text'));
            const value = input(Array.isArray(node.value) ? node.value.join(', ') : String(node.value ?? ''));
            const attributeLabel = label($t('Attribute code'), attribute);
            const kindLabel = label($t('Attribute value type'), kind);
            const valueLabel = label($t('Value (comma-separated for lists)'), value);

            row.className = 'kk-fields kk-condition-row';
            row.append(label($t('Field'), field), attributeLabel, label($t('Operator'), operator), kindLabel, valueLabel);

            function update() {
                const hasValue = !['exists', 'missing'].includes(operator.value);

                attributeLabel.hidden = field.value !== 'attribute';
                kindLabel.hidden = field.value !== 'attribute' || !hasValue;
                valueLabel.hidden = !hasValue;
                node.field = field.value === 'attribute' ? 'attribute:' + attribute.value.trim() : field.value;
                node.op = operator.value;
                if (!hasValue) {
                    delete node.value;
                    sync();
                    return;
                }
                const kindName = numericFields.includes(field.value) || ['gt', 'gte', 'lt', 'lte'].includes(node.op)
                    ? 'number' : (field.value === 'attribute' ? kind.value : 'text');
                node.value = ['in', 'not_in'].includes(node.op)
                    ? value.value.split(',').map(item => convert(item.trim(), kindName))
                    : convert(value.value.trim(), kindName);
                sync();
            }

            attributeLabel.hidden = fieldKey !== 'attribute';
            kindLabel.hidden = fieldKey !== 'attribute' || ['exists', 'missing'].includes(node.op);
            valueLabel.hidden = ['exists', 'missing'].includes(node.op);
            row.addEventListener('input', update);
            return row;
        }

        function renderGroup(node, depth) {
            const scope = document.createElement('div');
            const key = Object.keys(node).find(name => Object.hasOwn(groups, name));

            if (!key && typeof node.field === 'string' && typeof node.op === 'string') {
                return leaf(node);
            }
            if (!key || !Array.isArray(node[key]) || depth >= 6) {
                throw new Error('Invalid condition tree');
            }

            const children = node[key];
            const mode = select(groups, key);

            scope.className = 'kk-rule-group';
            scope.append(label($t('Condition group'), mode));
            mode.addEventListener('change', function () {
                Object.keys(node).forEach(name => delete node[name]);
                node[mode.value] = children;
                sync();
            });

            children.forEach(function (child, index) {
                const entry = document.createElement('div');

                entry.className = 'kk-condition';
                entry.append(renderGroup(child, depth + 1), button($t('Remove this condition'), function () {
                    children.splice(index, 1);
                    if (depth === 1 && children.length === 0) {
                        tree = null;
                    }
                    sync();
                    render();
                    host.querySelector('button')?.focus();
                }));
                scope.append(entry);
            });

            const actions = document.createElement('div');

            actions.className = 'kk-actions';
            actions.append(button($t('Add condition'), function () {
                children.push({field: 'sku', op: 'eq', value: ''});
                sync();
                render();
                host.querySelector('.kk-condition-row:last-child input')?.focus();
            }));
            if (depth < 5) {
                actions.append(button($t('Add nested group'), function () {
                    children.push({all: [{field: 'sku', op: 'eq', value: ''}]});
                    sync();
                    render();
                }));
            }
            scope.append(actions);

            return scope;
        }

        function render() {
            host.replaceChildren();
            if (tree === null) {
                host.append(button($t('Add the first condition'), function () {
                    tree = {all: [{field: 'sku', op: 'eq', value: ''}]};
                    sync();
                    render();
                    host.querySelector('select')?.focus();
                }));
            } else if (tree !== undefined) {
                try {
                    host.append(renderGroup(tree, 1));
                } catch (error) {
                    tree = undefined;
                }
            }
            if (tree === undefined) {
                const note = document.createElement('p');

                note.role = 'status';
                note.textContent = $t('Correct the JSON to use the condition builder.');
                host.append(note);
            }
        }

        source.addEventListener('change', parse);
        parse();
    };
});
