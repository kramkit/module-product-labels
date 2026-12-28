<?php

declare(strict_types=1);

namespace KramKit\ProductLabels\Block\Storefront;

use Magento\Catalog\Block\Product\View;

class ProductAnchor extends View
{
    protected function _toHtml(): string
    {
        $product = $this->getProduct();
        if (!$product || !$product->getId()) {
            return '';
        }

        return sprintf(
            '<span hidden data-kramkit-label-product="%d" data-kramkit-label-surface="product"'
                . ' data-kramkit-label-configurable="%d"></span>',
            (int) $product->getId(),
            (int) ($product->getTypeId() === 'configurable')
        );
    }
}
