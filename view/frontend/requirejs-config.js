var config = {
    config: {
        mixins: {
            'Magento_ConfigurableProduct/js/configurable': {
                'KramKit_ProductLabels/js/configurable-mixin': true
            },
            'Magento_Checkout/js/view/summary/item/details': {
                'KramKit_ProductLabels/js/checkout-item-mixin': true
            },
            'Magento_Swatches/js/swatch-renderer': {
                'KramKit_ProductLabels/js/swatch-mixin': true
            }
        }
    }
};
