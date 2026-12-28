<?php

declare(strict_types=1);

namespace KramKit\ProductLabels\Plugin;

use Magento\Catalog\Block\Product\Image;
use Magento\Catalog\Model\Product;
use Magento\Wishlist\Block\Customer\Wishlist\Item\Column\Image as WishlistImageBlock;

class WishlistImage
{
    public function afterGetImage(WishlistImageBlock $subject, Image $image, Product $thumbnail): Image
    {
        if ($image->getData('kramkit_product_label_surface') !== 'wishlist') {
            return $image;
        }

        $product = $subject->getItem()?->getProduct();
        if ($product && $product->getTypeId() === 'configurable') {
            $image->setData('kramkit_product_label_configurable', true);
            $image->setProductId($product->getId());
            if ((int) $product->getId() !== (int) $thumbnail->getId()) {
                $image->setData('kramkit_product_label_selected', (int) $thumbnail->getId());
            }
        }
        return $image;
    }
}
