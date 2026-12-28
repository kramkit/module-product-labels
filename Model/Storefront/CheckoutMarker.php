<?php

declare(strict_types=1);

namespace KramKit\ProductLabels\Model\Storefront;

use KramKit\ProductLabels\Model\Config;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Store\Model\StoreManagerInterface;

class CheckoutMarker implements ObserverInterface
{
    public function __construct(private readonly Config $config, private readonly StoreManagerInterface $stores)
    {
    }

    public function execute(Observer $observer): void
    {
        $block = $observer->getBlock();
        if ($block->getNameInLayout() !== 'product-type.simple'
            || $block->getParentBlock()?->getNameInLayout() !== 'cart-items.product-type-renderers'
        ) {
            return;
        }

        $item = (int) ($block->getData('quote_item')['item_id'] ?? 0);
        if (!$item || !$this->config->enabled((int) $this->stores->getStore()->getId())) {
            return;
        }

        $transport = $observer->getTransport();
        $transport->setHtml($transport->getHtml() . sprintf(
            '<span hidden data-kramkit-label-product="0" data-kramkit-label-surface="checkout"'
                . ' data-kramkit-label-item="%d"></span>',
            $item
        ));
    }
}
