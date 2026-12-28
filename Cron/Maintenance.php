<?php

declare(strict_types=1);

namespace KramKit\ProductLabels\Cron;

use KramKit\ProductLabels\Model\Config;
use KramKit\ProductLabels\Model\Storage\PageTags;
use KramKit\ProductLabels\Model\Storage\Publication;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\InventorySalesApi\Api\AreProductsSalableInterface;
use Magento\InventorySalesApi\Api\Data\SalesChannelInterface;
use Magento\InventorySalesApi\Api\StockResolverInterface;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

class Maintenance
{
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Publication $publication,
        private readonly PageTags $tags,
        private readonly Config $config,
        private readonly LockManagerInterface $lock,
        private readonly StoreManagerInterface $stores,
        private readonly StockResolverInterface $stocks,
        private readonly AreProductsSalableInterface $salability,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute(): void
    {
        $this->tags->sweep();
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName('kramkit_label_publication');
        $now = gmdate('Y-m-d H:i:s');
        $db->delete($this->resource->getTableName('kramkit_label_review'), ['expires_at <= ?' => $now]);
        foreach ($db->fetchAll($db->select()->from($table)->where('next_at <= ?', $now)->limit(200)) as $row) {
            $next = $this->publication->next(json_decode($row['payload'], true, 64, JSON_THROW_ON_ERROR));
            $db->update($table, ['next_at' => $next], [
                'store_id = ?' => $row['store_id'], 'campaign_id = ?' => $row['campaign_id'],
                'revision = ?' => $row['revision']
            ]);
        }
    }

    public function refreshStock(): void
    {
        $key = 'kramkit_productlabels_stock';
        if (!$this->lock->lock($key, 0)) {
            return;
        }
        try {
            $db = $this->resource->getConnection();
            $catalog = $this->resource->getTableName('kramkit_label_campaign');
            $monitored = [];
            foreach ($db->fetchAll($db->select()->from($catalog, ['draft', 'live', 'status'])) as $row) {
                if ($row['status'] === 'withdrawn') {
                    continue;
                }
                foreach ([$row['draft'], $row['status'] === 'active' ? $row['live'] : null] as $json) {
                    $rule = $json ? json_decode($json, true, 64, JSON_THROW_ON_ERROR) : null;
                    if (($rule['recipe'] ?? '') === 'back_in_stock') {
                        foreach ($rule['stores'] as $store) {
                            $monitored[$store] = true;
                        }
                    }
                }
            }
            foreach (array_keys($monitored) as $store) {
                if (!$this->config->enabled((int)$store)) {
                    continue;
                }
                try {
                    $this->observe((int)$store);
                } catch (\Throwable $e) {
                    $this->logger->error('Product Labels could not update availability.', ['store' => $store, 'exception' => $e]);
                }
            }
        } finally {
            $this->lock->unlock($key);
        }
    }

    private function observe(int $id): void
    {
        $store = $this->stores->getStore($id);
        $stock = (int)$this->stocks->execute(SalesChannelInterface::TYPE_WEBSITE, $store->getWebsite()->getCode())
            ->getStockId();
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName('kramkit_label_stock');
        $query = $db->select()->from(['p' => $this->resource->getTableName('catalog_product_entity')], ['sku', 'entity_id'])
            ->joinInner(['pw' => $this->resource->getTableName('catalog_product_website')],
                'p.entity_id = pw.product_id', [])->where('pw.website_id = ?', $store->getWebsiteId())
            ->where('p.type_id IN (?)', ['simple', 'virtual','downloadable'])->order('p.entity_id');
        $last = 0;
        do {
            $skus = $db->fetchPairs((clone $query)->where('p.entity_id > ?', $last)->limit(250));
            if (!$skus) {
                break;
            }
            $last = (int)end($skus);
            $previous = $db->fetchAssoc($db->select()->from($table, ['product_id', 'available', 'restocked_at'])
                ->where('store_id = ?', $id)->where('product_id IN (?)', array_values($skus)));
            $rows = [];
            $now = gmdate('Y-m-d H:i:s');
            foreach ($this->salability->execute(array_map('strval', array_keys($skus)), $stock) as $result) {
                $product = $skus[$result->getSku()] ?? null;
                if (!$product || (int)$result->getStockId() !== $stock) {
                    continue;
                }
                $old = $previous[$product] ?? null;
                $available = $result->isSalable();
                $restocked = $old && !$old['available'] && $available ? $now : ($old['restocked_at'] ?? null);
                $rows[] = [
                    'store_id' => $id, 'product_id' => $product, 'available' => (int)$available,
                    'checked_at' => $now, 'restocked_at' => $available ? $restocked : null
                ];
            }
            if ($rows) {
                $db->insertOnDuplicate($table, $rows, ['available', 'restocked_at', 'checked_at']);
            }
        } while (count($skus) === 250);
    }
}
