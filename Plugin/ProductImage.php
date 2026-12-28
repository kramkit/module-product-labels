<?php

declare(strict_types=1);

namespace KramKit\ProductLabels\Plugin;

use KramKit\ProductLabels\Model\Config;
use Magento\Catalog\Block\Product\Image;
use Magento\Catalog\Block\Product\ImageFactory;
use Magento\Catalog\Model\Product;
use Magento\Store\Model\StoreManagerInterface;

class ProductImage
{
    private const SURFACES = [
        'category_page_grid' => 'list',
        'category_page_list' => 'list',
        'related_products_list' => 'related',
        'upsell_products_list' => 'upsell',
        'cart_cross_sell_products' => 'crosssell',
        'new_products_content_widget_grid' => 'widget',
        'new_products_content_widget_list' => 'widget',
        'side_column_widget_product_thumbnail' => 'widget',
        'new_products_images_only_widget' => 'widget',
        'wishlist_thumbnail' => 'wishlist',
        'customer_shared_wishlist' => 'wishlist',
        'product_comparison_list' => 'compare',
    ];

    private ?bool $enabled = null;

    public function __construct(private readonly Config $config, private readonly StoreManagerInterface $stores)
    {
    }

    public function afterCreate(ImageFactory $subject, Image $image, Product $product, string $imageId): Image
    {
        if (!isset(self::SURFACES[$imageId]) || !(int) $product->getId()) {
            return $image;
        }

        $this->enabled ??= $this->config->enabled((int) $this->stores->getStore()->getId());
        if ($this->enabled) {
            $image->setData('kramkit_product_label_surface', self::SURFACES[$imageId]);
            $image->setData('kramkit_product_label_configurable', $product->getTypeId() === 'configurable');
        }
        return $image;
    }
}
