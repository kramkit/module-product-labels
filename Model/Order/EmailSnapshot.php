<?php

declare(strict_types=1);

namespace KramKit\ProductLabels\Model\Order;

use KramKit\ProductLabels\Model\Campaigns;
use KramKit\ProductLabels\Model\Config;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Item as QuoteItem;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Item as OrderItem;
use Magento\Store\Model\ScopeInterface;
use WeakMap;

class EmailSnapshot
{
    public const MAX_NOTES = 24;

    private const PATH = 'kramkit_productlabels/order_email/';
    private const TYPES = ['simple', 'virtual'];

    /** @var WeakMap<Order, array{store: int, notes: array}> */
    private WeakMap $pending;

    public function __construct(
        private readonly Config $config,
        private readonly ScopeConfigInterface $settings,
        private readonly Campaigns $campaigns
    ) {
        $this->pending = new WeakMap();
    }

    public function prepare(Order $order, Quote $quote, int $now): void
    {
        unset($this->pending[$order]);
        $store = (int)$order->getStoreId();
        if ($store < 1 || $store !== (int)$quote->getData('store_id') || $order->getEntityId()
            || !$quote->getId() || (int)$quote->getId() !== (int)$order->getQuoteId()
            || !$this->config->enabled($store)
            || !$this->settings->isSetFlag(self::PATH . 'enabled', ScopeInterface::SCOPE_STORE, $store)
        ) {
            return;
        }
        $recipient = $this->audience((int)$order->getCustomerId(), $order->getCustomerIsGuest());
        $group = $order->getCustomerGroupId();
        if ($recipient === null || $group === null || (int)$group !== (int)$quote->getCustomerGroupId()
            || (int)$order->getCustomerId() !== (int)$quote->getCustomerId()
            || $recipient !== $this->audience((int)$quote->getCustomerId(), $quote->getCustomerIsGuest())
        ) {
            return;
        }

        $definition = (string)$this->settings->getValue(self::PATH . 'rules', ScopeInterface::SCOPE_STORE, $store);
        $rules = EmailRules::parse($definition, $store)[$recipient] ?? [];
        if (!$rules) {
            return;
        }
        $items = $this->purchasedItems($order, $quote, $rules, $store);
        if (!$items) {
            return;
        }
        $campaigns = array_column($this->campaigns->active($store), null, 'id');
        $notes = [];
        foreach ($items as $sku => $name) {
            $rule = $rules[$sku];
            $campaign = $campaigns[$rule['campaign_id']] ?? [];
            if ($this->eligible($campaign, $rule['revision'], (string)$sku, $store, (int)$group, $now)) {
                $notes[] = ['product' => $name, 'text' => $rule['text']];
            }
        }
        if ($notes && count($notes) <= self::MAX_NOTES) {
            $this->pending[$order] = ['store' => $store, 'notes' => $notes];
        }
    }

    public function take(Order $order): ?array
    {
        $record = $this->pending[$order] ?? null;
        unset($this->pending[$order]);
        return $record;
    }

    private function purchasedItems(Order $order, Quote $quote, array $rules, int $store): array
    {
        $items = [];
        foreach ($order->getAllVisibleItems() as $item) {
            if (!$item instanceof OrderItem || $item->getParentItem() || !isset($rules[(string)$item->getSku()])
                || !in_array($item->getProductType(), self::TYPES, true) || (float)$item->getQtyOrdered() <= 0.0
                || (int)$item->getStoreId() !== $store || (int)$item->getProductId() < 1
            ) {
                continue;
            }
            $original = $quote->getItemById((int)$item->getQuoteItemId());
            if (!$original instanceof QuoteItem || $original->getParentItem() || $original->getParentItemId()
                || (int)$original->getProductId() !== (int)$item->getProductId()
                || $original->getData(QuoteItem::KEY_PRODUCT_TYPE) !== $item->getProductType()
                || $original->getSku() !== $item->getSku()
            ) {
                continue;
            }
            $name = (string)$item->getName();
            if ($name !== '') {
                $items[(string)$item->getSku()] ??= $name;
            }
        }
        return $items;
    }

    private function eligible(array $campaign, int $revision, string $sku, int $store, int $group, int $now): bool
    {
        return ($campaign['revision'] ?? null) === $revision && $campaign['recipe'] === 'manual'
            && $campaign['family'] !== 'offer'
            && $campaign['all_products'] === false && $campaign['categories'] === [] && $campaign['conditions'] === []
            && in_array($store, $campaign['stores'], true) && in_array('checkout', $campaign['surfaces'], true)
            && in_array($sku, $campaign['skus'], true) && !in_array($sku, $campaign['exclude'], true)
            && (!$campaign['groups'] || in_array($group, $campaign['groups'], true))
            && $campaign['start'] <= $now && (!$campaign['end'] || $campaign['end'] > $now);
    }

    private function audience(int $id, mixed $guest): ?string
    {
        return match (true) {
            $id === 0 && in_array($guest, [true, 1, '1'], true) => 'guest',
            $id > 0 && in_array($guest, [false, 0, '0', null], true) => 'registered',
            default => null,
        };
    }
}
