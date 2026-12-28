<?php

declare(strict_types=1);

namespace KramKit\ProductLabels\Model\Storefront;

use Magento\Checkout\Model\Session;

class QuoteItems
{
    public function __construct(private readonly Session $checkoutSession)
    {
    }

    public function forStore(int $storeId): array
    {
        $quote = $this->checkoutSession->getQuote();
        if (!(int) $quote->getId() || !$quote->getIsActive() || (int) $quote->getStoreId() !== $storeId) {
            return [];
        }

        $items = [];
        foreach ($quote->getAllVisibleItems() as $item) {
            $product = (int) $item->getProductId();
            $selected = 0;
            if ($item->getProductType() === 'configurable') {
                $children = $item->getChildren();
                if (!is_array($children) || count($children) !== 1) {
                    continue;
                }
                $selected = (int) reset($children)->getProductId();
                if (!$selected || $selected === $product) {
                    continue;
                }
            }
            $items[(int) $item->getId()] = ['product' => $product, 'selected' => $selected];
        }
        return $items;
    }
}
