define(['jquery'], function ($) {
    'use strict';

    return function (Widget) {
        $.widget('mage.configurable', Widget, {
            _configureElement: function (element) {
                this._super(element);

                var settings = Array.from(this.options.settings || []),
                    complete = settings.length && settings.every(function (setting) {
                        return setting.config && Boolean(setting.value);
                    }),
                    variants = this.options.spConfig.index || {},
                    selected = complete && Object.keys(variants).find(function (id) {
                        return settings.every(function (setting) {
                            return String(variants[id][setting.config.id]) === setting.value;
                        });
                    });

                this.element[0].dispatchEvent(new CustomEvent('kramkit-label-selection', {
                    bubbles: true,
                    detail: {
                        product: this.options.spConfig.productId,
                        selected: selected || 0,
                        partial: !selected && settings.some(function (setting) {
                            return Boolean(setting.value);
                        })
                    }
                }));
            }
        });

        return $.mage.configurable;
    };
});
