define(['jquery'], function ($) {
    'use strict';

    return function (Widget) {
        $.widget('mage.SwatchRenderer', Widget, {
            _Rebuild: function () {
                this._super();

                var attributes = Object.keys(this.options.jsonConfig.attributes || {}),
                    selected = this.element.find('.' + this.options.classes.attributeClass + '[data-option-selected]'),
                    complete = attributes.length && attributes.length === selected.length,
                    product = this.options.jsonConfig.productId;

                this.element[0].dispatchEvent(new CustomEvent('kramkit-label-selection', {
                    bubbles: true,
                    detail: {
                        product: product,
                        selected: complete ? this.getProductId() : 0,
                        partial: selected.length > 0 && (!complete || !this.getProductId())
                    }
                }));
            }
        });

        return $.mage.SwatchRenderer;
    };
});
