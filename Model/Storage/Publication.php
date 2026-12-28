<?php

declare(strict_types=1);

namespace KramKit\ProductLabels\Model\Storage;

use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\EntityManager\MetadataPool;

class Publication
{
    public function __construct(
        private readonly ResourceConnection $db,
        private readonly MetadataPool $metadata
    ) {
    }

    public function hasAny(int $store): bool
    {
        $connection = $this->db->getConnection();
        return (bool)$connection->fetchOne($connection->select()
            ->from($this->db->getTableName('kramkit_label_publication'), ['campaign_id'])
            ->where('store_id = ?', $store)->limit(1));
    }

    /**
     * Expand parent IDs to all related children, including hidden selections. Never index eligibility,
     * stock, prices or user state. Legacy and global revisions remain candidates until rebuilt.
     */
    public function active(int $store, array $productIds = []): array
    {
        $connection = $this->db->getConnection();
        $query = $connection->select()->from(['p' => $this->db->getTableName('kramkit_label_publication')],
            ['campaign_id', 'revision', 'payload'])->where('p.store_id = ?', $store)->order('p.campaign_id');
        if ($productIds) {
            $ids = array_unique(array_map('intval', $productIds));
            $key = $connection->quoteIdentifier($this->metadata->getMetadata(ProductInterface::class)->getLinkField());
            $table = fn (string $name): string => $connection->quoteIdentifier($this->db->getTableName($name));
            $products = $table('catalog_product_entity');
            $links = $table('catalog_product_super_link');
            $categories = $table('catalog_category_product');
            $candidates = $table('kramkit_label_candidate');
            $filter = $connection->quoteInto('e.entity_id IN (?)', $ids);
            // Some Magento select renderers omit useStraightJoin() inside UNION branches.
            // Start from the page in each branch, even when one category contains the entire catalog.
            $requested = "SELECT e.entity_id AS product_id FROM $products e WHERE $filter
                UNION SELECT l.product_id FROM $products e
                STRAIGHT_JOIN $links l ON l.parent_id = e.$key WHERE $filter";
            $bySku = "SELECT c.campaign_id, c.revision FROM ($requested) r
                STRAIGHT_JOIN $products i ON i.entity_id = r.product_id
                STRAIGHT_JOIN $candidates c ON c.store_id = $store AND c.sku = i.sku
                AND c.sku <> '' AND c.category_id = 0";
            $byCategory = "SELECT c.campaign_id, c.revision FROM ($requested) r
                STRAIGHT_JOIN $categories m ON m.product_id = r.product_id
                STRAIGHT_JOIN $candidates c ON c.store_id = $store AND c.sku = '' AND c.category_id = m.category_id";
            // UNION removes duplicate matches across cards, SKUs and categories.
            $matching = $connection->select()->union([$bySku, $byCategory]);
            $query->joinLeft(['hit' => $matching],
                'hit.campaign_id = p.campaign_id AND hit.revision = p.revision', [])
                ->where('p.indexed = 0 OR hit.campaign_id IS NOT NULL');
        }
        $rows = $connection->fetchAll($query);
        $result = [];
        foreach ($rows as $row) {
            $result[] = ['id' => (int)$row['campaign_id'], 'revision' => (int)$row['revision']]
                + json_decode($row['payload'], true, 64, JSON_THROW_ON_ERROR);
        }
        return $result;
    }

    public function replace(int $id, int $version, ?array $data): void
    {
        $db = $this->db->getConnection();
        $table = $this->db->getTableName('kramkit_label_publication');
        $db->delete($table, ['campaign_id = ?' => $id]);
        $index = $this->db->getTableName('kramkit_label_candidate');
        $db->delete($index, ['campaign_id = ?' => $id]);
        if (!$data) {
            return;
        }
        $payload = json_encode($data, JSON_THROW_ON_ERROR);
        // Magento SKU comparisons use database collation. The engine checks the precise
        // merchant text again, so a case-insensitive match can only widen this candidate set.
        $indexed = !$data['all_products'] && ($data['skus'] || $data['categories']);
        $targets = [];
        if ($indexed) {
            foreach ($data['skus'] as $sku) {
                $targets[] = [$sku, 0];
            }
            foreach ($data['categories'] as $category) {
                $targets[] = ['', $category];
            }
        }
        $rows = [];
        foreach ($data['stores'] as $store) {
            $rows[] = [
                'store_id' => $store, 'campaign_id' => $id, 'revision' => $version,
                'indexed' => (int)$indexed, 'payload' => $payload, 'next_at' => $this->next($data)
            ];
        }
        foreach (array_chunk($targets, 500) as $chunk) {
            foreach ($data['stores'] as $store) {
                $values = [];
                foreach ($chunk as [$sku, $category]) {
                    $values[] = ['store_id' => $store, 'campaign_id' => $id, 'revision' => $version,
                        'sku' => $sku, 'category_id' => $category];
                }
                $db->insertOnDuplicate($index, $values, ['revision']);
            }
        }
        if ($rows) {
            $db->insertMultiple($table, $rows);
        }
    }

    public function next(array $data): ?string
    {
        $now = time();
        foreach (['start', 'end'] as $key) {
            if ((int)$data[$key] > $now) {
                return gmdate('Y-m-d H:i:s', $data[$key]);
            }
        }
        return null;
    }
}
