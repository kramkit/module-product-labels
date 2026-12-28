<?php

declare(strict_types=1);

namespace KramKit\ProductLabels\Plugin;

use KramKit\ProductLabels\Model\Config;
use Magento\Catalog\Block\Product\Image;
use Magento\Checkout\Block\Cart\Item\Renderer;
use Magento\Store\Model\StoreManagerInterface;

class CartImage
{
    public function __construct(private readonly Config $config, private readonly StoreManagerInterface $stores)
    {
    }

    public function afterGetImage(Renderer $subject, Image $image, $product, string $imageId): Image
    {
        if ($imageId === 'cart_page_product_thumbnail' && $subject->getItem()?->getId()
            && $this->config->enabled((int) $this->stores->getStore()->getId())
        ) {
            $image->setData('kramkit_product_label_surface', 'cart');
            $image->setData('kramkit_product_label_item', (int) $subject->getItem()->getId());
        }
        return $image;
    }
}
