<?php
declare(strict_types=1);

namespace KramKit\ProductLabels\Plugin;

use KramKit\ProductLabels\Model\Config;
use Magento\Catalog\Block\Product\Price;
use Magento\Catalog\Model\Product;
use Magento\Framework\Pricing\Render;
use Magento\Framework\Pricing\SaleableInterface;
use Magento\Store\Model\StoreManagerInterface;

class PriceMarker
{
    public function __construct(private readonly Config $config, private readonly StoreManagerInterface $stores)
    {
    }

    public function afterToHtml(Price $subject, string $html): string
    {
        if ($subject->getNameInLayout() !== 'product.info.price' || $html === ''
            || !$this->config->enabled((int)$this->stores->getStore()->getId())
            || str_contains($html, 'data-kramkit-price=') || !$subject->getProduct()
        ) {
            return $html;
        }
        return $html . '<span hidden data-kramkit-price="' . (int)$subject->getProduct()->getId() . '"></span>';
    }

    public function afterRender(Render $subject, string $html, $priceCode, SaleableInterface $saleableItem): string
    {
        if ($priceCode !== 'final_price' || !$saleableItem instanceof Product || $html === ''
            || !$this->config->enabled((int)$this->stores->getStore()->getId())
        ) {
            return $html;
        }

        return $html . '<span hidden data-kramkit-price="' . (int)$saleableItem->getId() . '"></span>';
    }
}
