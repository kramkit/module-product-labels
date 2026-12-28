<?php
declare(strict_types=1);

namespace KramKit\ProductLabels\Model\Decision;

use Magento\Framework\App\ResourceConnection;
use Magento\InventoryConfigurationApi\Api\GetStockItemConfigurationInterface;
use Magento\InventorySalesApi\Api\AreProductsSalableForRequestedQtyInterface;
use Magento\InventorySalesApi\Api\Data\IsProductSalableForRequestedQtyRequestInterfaceFactory;
use Magento\InventorySalesApi\Api\Data\SalesChannelInterface;
use Magento\InventorySalesApi\Api\StockResolverInterface;
use Magento\InventorySalesApi\Model\GetSalableQtyInterface;
use Magento\InventorySalesApi\Model\GetStockItemsDataInterface;
use Magento\Store\Model\Store;
use Psr\Log\LoggerInterface;

class Inventory
{
    public const SIMPLE_TYPES = ['simple', 'virtual', 'downloadable'];

    public function __construct(
        private readonly StockResolverInterface $stocks,
        private readonly GetStockItemsDataInterface $stockItems,
        private readonly AreProductsSalableForRequestedQtyInterface $salability,
        private readonly IsProductSalableForRequestedQtyRequestInterfaceFactory $requests,
        private readonly GetStockItemConfigurationInterface $configuration,
        private readonly GetSalableQtyInterface $quantity,
        private readonly ResourceConnection $resources,
        private readonly LoggerInterface $logger
    ) {
    }

    public function load(array $products, Store $store, array $dependencies, array $context): array
    {
        $now = time();
        if (!$products || !$dependencies['stock']
            || (empty($context['preview']) && abs($now - $context['time']) > 15)
        ) {
            return [];
        }
        $idsBySku = [];
        foreach ($products as $id => $product) {
            if (in_array($product->getTypeId(), self::SIMPLE_TYPES, true)) {
                $idsBySku[$product->getSku()] = $id;
            }
        }
        if (!$idsBySku) {
            return [];
        }

        try {
            $stockId = (int)$this->stocks->execute(SalesChannelInterface::TYPE_WEBSITE, $store->getWebsite()->getCode())
                ->getStockId();
            $skus = array_map('strval', array_keys($idsBySku));
            $rows = $this->stockItems->execute($skus, $stockId) ?? [];
            $eligible = array_intersect_key($idsBySku, array_filter($rows));
            $requests = [];
            foreach ($eligible as $sku => $id) {
                $requests[] = $this->requests->create(['sku' => (string)$sku, 'qty' => 1.0]);
            }
            $purchasable = [];
            $salable = [];
            foreach ($requests ? $this->salability->execute($requests, $stockId) : [] as $result) {
                if ($result->getStockId() === $stockId) {
                    $sku = $result->getSku();
                    $purchasable[$sku] = $result->isSalable();
                    if ($purchasable[$sku]) {
                        $salable[$sku] = true;
                        continue;
                    }
                    foreach ($result->getErrors() as $error) {
                        if ($error->getCode() === 'is_any_source_item_in_stock-no_source_items_in_stock') {
                            $salable[$sku] = false;
                            break;
                        }
                        if ($error->getCode() === 'is_salable_with_reservations-not_enough_qty') {
                            $salable[$sku] = $this->depleted($sku, $stockId);
                        }
                    }
                }
            }
            $restocked = !empty($dependencies['restock_ids'])
                ? $this->restocked((int)$store->getId(), $dependencies['restock_ids']) : [];
        } catch (\Throwable $exception) {
            $this->logger->warning('Product Labels could not verify stock evidence.', ['exception' => $exception]);
            return [];
        }

        $facts = [];
        foreach ($eligible as $sku => $id) {
            $row = $rows[$sku];
            $quantityAllowed = isset($dependencies['quantity_ids'][$id]) && ($purchasable[$sku] ?? false);
            $quantity = $quantityAllowed
                ? $this->quantity((string)$sku, $stockId, $row)
                : null;
            $facts[$id] = [
                'purchasable' => $purchasable[$sku] ?? null,
                'salable' => array_key_exists($sku, $salable)
                    ? $salable[$sku] : ($row[GetStockItemsDataInterface::IS_SALABLE] ? null : false),
                'stock_qty' => $quantity,
                'stock_until' => $now + 30,
                'restocked_at' => $restocked[$id] ?? 0,
            ];
        }
        foreach ($restocked as $id => $time) {
            $facts[$id]['restocked_at'] = $time;
        }
        return $facts;
    }

    /** A failed one-unit request cannot establish that a fractionally sold product is unavailable. */
    private function depleted(string $sku, int $stockId): ?bool
    {
        try {
            $quantity = $this->quantity->execute($sku, $stockId);
            return is_finite($quantity) && $quantity <= 0.0 ? false : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function quantity(string $sku, int $stockId, array $row): ?float
    {
        try {
            $configuration = $this->configuration->execute($sku, $stockId);
            if (!$configuration->isManageStock() || $configuration->getBackorders()
                || !$row[GetStockItemsDataInterface::IS_SALABLE]
            ) {
                return null;
            }
            $quantity = $this->quantity->execute($sku, $stockId);
        } catch (\Throwable) {
            return null;
        }
        return is_finite($quantity) ? max(0.0, $quantity) : null;
    }

    private function restocked(int $store, array $ids): array
    {
        $connection = $this->resources->getConnection();
        $rows = $connection->fetchPairs($connection->select()->from(
            $this->resources->getTableName('kramkit_label_stock'),
            ['product_id', 'restocked_at']
        )->where('store_id = ?', $store)->where('product_id IN (?)', $ids));
        return array_map(static fn ($date): int => $date ? (int)strtotime($date . ' UTC') : 0, $rows);
    }
}
