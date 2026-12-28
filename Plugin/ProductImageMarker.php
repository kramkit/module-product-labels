<?php

declare(strict_types=1);

namespace KramKit\ProductLabels\Plugin;

use Magento\Catalog\Block\Product\Image;
use Magento\Framework\Escaper;

class ProductImageMarker
{
    public function __construct(private readonly Escaper $escaper)
    {
    }

    public function afterToHtml(Image $image, string $html): string
    {
        $surface = (string) $image->getData('kramkit_product_label_surface');
        if ($html === '' || $surface === '') {
            return $html;
        }

        return $html . sprintf(
            '<span hidden data-kramkit-label-product="%d" data-kramkit-label-surface="%s"'
                . ' data-kramkit-label-configurable="%d" data-kramkit-label-selected="%d"'
                . ' data-kramkit-label-item="%d"></span>',
            (int) $image->getProductId(),
            $this->escaper->escapeHtmlAttr($surface),
            (int) $image->getData('kramkit_product_label_configurable'),
            (int) $image->getData('kramkit_product_label_selected'),
            (int) $image->getData('kramkit_product_label_item')
        );
    }
}
