define([], function () {
    'use strict';

    return function (Component) {
        return Component.extend({
            getNameUnsanitizedHtml: function (quoteItem) {
                var name = this._super(quoteItem),
                    item = Number(quoteItem.item_id);

                if (!Number.isSafeInteger(item) || item < 1 || item > 2147483647) {
                    return name;
                }
                return name + '<span hidden data-kramkit-label-product="0" data-kramkit-label-surface="checkout"'
                    + ' data-kramkit-label-item="' + item + '"></span>';
            }
        });
    };
});
