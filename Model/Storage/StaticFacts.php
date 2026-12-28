<?php

declare(strict_types=1);

namespace KramKit\ProductLabels\Model\Storage;

use KramKit\ProductLabels\Model\Decision\Access as Policy;
use KramKit\ProductLabels\Model\Decision\Conditions;
use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Catalog\Model\Product;
use Magento\Eav\Model\Config as AttributeConfig;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use Magento\Framework\EntityManager\MetadataPool;
use Magento\Framework\UrlInterface;
use Magento\InventoryIndexer\Model\StockIndexTableNameResolverInterface;
use Magento\InventorySalesApi\Api\Data\SalesChannelInterface;
use Magento\InventorySalesApi\Api\StockResolverInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\Store;

/**
 * Resolve the store overrides and category memberships of static badges in one bounded catalog read.
 * A null result delegates the whole batch to the full product pipeline.
 */
class StaticFacts
{
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly MetadataPool $metadata,
        private readonly AttributeConfig $attributes,
        private readonly Policy $policy,
        private readonly Conditions $conditions,
        private readonly ScopeConfigInterface $config,
        private readonly StockIndexTableNameResolverInterface $stockIndex,
        private readonly StockResolverInterface $stockResolver
    ) {
    }

    public function load(array $ids, array $context, array $campaigns, Store $store): ?array
    {
        if (!empty($context['selection']) || !$campaigns
            || $this->metadata->getMetadata(ProductInterface::class)->getLinkField() !== 'entity_id'
        ) {
            return null;
        }
        foreach ($campaigns as $rule) {
            if (!in_array($rule['recipe'], ['manual', 'collection', 'spotlight', 'exclusive'], true)
                || (!$this->conditions->usesOnlyCatalogFields($rule['conditions']))
            ) {
                return null;
            }
        }
        $actions = $this->policy->actions($ids, $context);
        $ids = array_values(array_filter($ids, static fn ($id) =>
            in_array($actions[$id] ?? null, ['allow', 'cart', 'price'], true)
        ));
        if (!$ids) {
            return [];
        }
        $storeId = (int)$store->getId();
        $db = $this->resource->getConnection();
        $query = $db->select()->from(['p' => $this->resource->getTableName('catalog_product_entity')],
            ['entity_id', 'sku', 'type_id', 'attribute_set_id'])
            ->joinInner(['w' => $this->resource->getTableName('catalog_product_website')],
                'w.product_id = p.entity_id', [])
            ->where('w.website_id = ?', (int)$store->getWebsiteId())
            ->where('p.entity_id IN (?)', $ids)
            ->joinLeft(['c' => $this->resource->getTableName('catalog_category_product')],
                'c.product_id = p.entity_id', ['category_id']);
        $fields = ['visibility' => 'int', 'status' => 'int', 'name' => 'varchar'];
        if (!empty($context['preview'])) {
            $fields['thumbnail'] = 'varchar';
        }
        foreach ($fields as $field => $type) {
            $id = (int)$this->attributes->getAttribute(Product::ENTITY, $field)->getAttributeId();
            $table = $this->resource->getTableName('catalog_product_entity_' . $type);
            foreach (['base' => 0, 'local' => $storeId] as $scope => $scopeId) {
                $alias = $scope . '_' . $field;
                $query->joinLeft([$alias => $table],
                    "$alias.entity_id = p.entity_id AND $alias.attribute_id = $id AND $alias.store_id = $scopeId", []);
            }
            $query->columns([$field => new \Zend_Db_Expr(
                "IF(local_$field.value_id IS NULL,base_$field.value,local_$field.value)"
            )]);
        }
        $filterStock = $this->joinListingStock($query, $store, $context, 'p');
        $media = $store->getBaseUrl(UrlInterface::URL_TYPE_MEDIA, true);
        $timezone = (string)$this->config->getValue('general/locale/timezone', ScopeInterface::SCOPE_STORE, $storeId);
        $items = [];
        foreach ($db->fetchAll($query) as $row) {
            if ($filterStock && !$row['kpl_indexed_stock']
                && self::listing($context['placements'][$row['entity_id']] ?? $context['surface'])
            ) {
                continue;
            }
            if ($row['type_id'] !== 'simple') {
                return null;
            }
            if ((int)$row['status'] !== 1 || !in_array((int)$row['visibility'], [2, 3, 4], true)) {
                continue;
            }
            $id = (int)$row['entity_id'];
            $items[$id] ??= [
                'id' => $id, 'type' => 'simple', 'store_timezone' => $timezone, 'sku' => (string)$row['sku'], 'name' => (string)$row['name'],
                'visible' => true, 'can_buy' => $actions[$id] === 'allow', 'price_visible' => false,
                'categories' => [], 'conditions' => [
                    'sku' => (string)$row['sku'], 'type' => 'simple', 'attribute_set' => (int)$row['attribute_set_id']
                ], 'media_url' => $media, 'thumbnail' => (string)($row['thumbnail'] ?? ''),
                'variants' => [], 'selected_id' => null, 'invalid_selection' => false
            ];
            if ($row['category_id'] !== null) {
                $items[$id]['categories'][] = (int)$row['category_id'];
            }
        }
        return $items;
    }

    /** Apply the same listing policy to simple batches and full Magento collections. */
    public function joinListingStock(Select $query, Store $store, array $context, string $alias): bool
    {
        if ((!isset($context['placements']) && !self::listing($context['surface']))
            || $this->config->isSetFlag('cataloginventory/options/show_out_of_stock', ScopeInterface::SCOPE_STORE, $store->getId())
        ) {
            return false;
        }
        $stock = $this->stockResolver->execute(SalesChannelInterface::TYPE_WEBSITE, $store->getWebsite()->getCode());
        if ((int)$stock->getStockId() === 1) {
            $query->joinLeft(['kpl_stock' => $this->resource->getTableName('cataloginventory_stock_status')],
                "kpl_stock.product_id = $alias.entity_id AND kpl_stock.website_id = 0 AND kpl_stock.stock_id = 1",
                ['kpl_indexed_stock' => 'stock_status']);
        } else {
            $query->joinLeft(['kpl_stock' => $this->stockIndex->execute((int)$stock->getStockId())],
                "kpl_stock.sku = $alias.sku", ['kpl_indexed_stock' => 'is_salable']);
        }
        return true;
    }

    private static function listing(string $surface): bool
    {
        return in_array($surface, ['list', 'widget', 'related', 'upsell', 'crosssell'], true);
    }
}
