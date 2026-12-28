<?php
declare(strict_types=1);

namespace KramKit\ProductLabels\Model\Decision;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Module\Manager as ModuleManager;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\Store;
use Magento\Review\Model\Review;

class SignalSources
{
    private const BATCH = 500;
    private const MAX_ORDERS = 20000;
    private const MAX_LINES = 60000;
    private const MAX_MEMBERSHIPS = 100000;
    private const MAX_REVIEWS = 15000;
    private const MAX_VOTES = 60000;

    public function __construct(
        private readonly ResourceConnection $database,
        private readonly ModuleManager $modules,
        private readonly ScopeConfigInterface $config,
        private readonly SignalMetrics $metrics
    ) {
    }

    /** Null is unavailable evidence. An empty array is a complete read with no qualifying observations. */
    public function orders(Store $store, int $asOf): ?array
    {
        if (!$this->modules->isEnabled('Magento_Sales')) {
            return null;
        }
        $connection = $this->database->getConnection('sales');
        $connection->beginTransaction();
        try {
            $result = $this->readOrders($store, $asOf);
            $connection->commit();
        } catch (\Throwable $exception) {
            $connection->rollBack();
            throw $exception;
        }
        if ($result === null || !$result) {
            return $result;
        }
        return $this->winners($store, $result);
    }

    public function reviews(Store $store, int $asOf): ?array
    {
        if (!$this->modules->isEnabled('Magento_Review') || !$this->config->isSetFlag(
            'catalog/review/active',
            ScopeInterface::SCOPE_STORE,
            $store->getId()
        )) {
            return null;
        }
        $connection = $this->database->getConnection();
        $connection->beginTransaction();
        try {
            $result = $this->readRatings((int)$store->getId(), $asOf);
            $connection->commit();
            return $result;
        } catch (\Throwable $exception) {
            $connection->rollBack();
            throw $exception;
        }
    }

    private function readOrders(Store $store, int $asOf): ?array
    {
        $connection = $this->database->getConnection('sales');
        $rows = $connection->fetchPairs($connection->select()->from(
            $this->database->getTableName('sales_order', 'sales'),
            ['entity_id', 'created_at']
        )->where('store_id = ?', (int)$store->getId())
            ->where('state IN (?)', ['processing', 'complete', 'closed'])
            ->where('created_at >= ?', $this->utc($asOf - 60 * SignalMetrics::DAY))
            ->where('created_at < ?', $this->utc($asOf))
            ->limit(self::MAX_ORDERS + 1));
        if (count($rows) > self::MAX_ORDERS) {
            return null;
        }
        if (!$rows) {
            return [];
        }
        $orders = array_map(static fn ($date): int => (int)strtotime($date . ' UTC'), $rows);
        $lines = [];
        foreach (array_chunk(array_keys($orders), self::BATCH) as $ids) {
            $items = $connection->fetchAll($connection->select()->from(
                $this->database->getTableName('sales_order_item', 'sales'),
                ['order_id', 'product_id', 'qty_ordered', 'qty_canceled', 'qty_invoiced', 'qty_refunded']
            )->where('order_id IN (?)', $ids)->where('parent_item_id IS NULL')->where('product_id > 0')
                ->where('qty_invoiced > 0')->limit(self::MAX_LINES - count($lines) + 1));
            array_push($lines, ...$items);
            if (count($lines) > self::MAX_LINES) {
                return null;
            }
        }
        return $this->metrics->salesWindows($orders, $lines, $asOf);
    }

    private function winners(Store $store, array $sales): ?array
    {
        $connection = $this->database->getConnection();
        $root = $connection->fetchOne($connection->select()->from(
            $this->database->getTableName('catalog_category_entity'),
            ['path']
        )->where('entity_id = ?', (int)$store->getRootCategoryId()));
        if (!is_string($root) || $root === '') {
            return null;
        }

        $memberships = [];
        foreach (array_chunk(array_keys($sales), self::BATCH) as $products) {
            $rows = $connection->fetchAll($connection->select()->from(
                ['membership' => $this->database->getTableName('catalog_category_product')],
                ['category_id', 'product_id']
            )->joinInner(
                ['category' => $this->database->getTableName('catalog_category_entity')],
                'category.entity_id = membership.category_id',
                []
            )->joinInner(
                ['website' => $this->database->getTableName('catalog_product_website')],
                'website.product_id = membership.product_id',
                []
            )->where('membership.product_id IN (?)', $products)
                ->where('website.website_id = ?', (int)$store->getWebsiteId())
                ->where('category.path LIKE ?', $root . '/%')
                ->limit(self::MAX_MEMBERSHIPS - count($memberships) + 1));
            array_push($memberships, ...$rows);
            if (count($memberships) > self::MAX_MEMBERSHIPS) {
                return null;
            }
        }
        return $this->metrics->categoryWindowWinners($sales, $memberships);
    }

    private function readRatings(int $store, int $asOf): ?array
    {
        $connection = $this->database->getConnection();
        $pairs = $connection->fetchPairs($connection->select()->from(
            ['rv' => $this->database->getTableName('review')],
            ['review_id', 'entity_pk_value']
        )->joinInner(
            ['scope' => $this->database->getTableName('review_store')],
            'scope.review_id = rv.review_id',
            []
        )->joinInner(
            ['entity' => $this->database->getTableName('review_entity')],
            'entity.entity_id = rv.entity_id',
            []
        )->where('entity.entity_code = ?', 'product')->where('scope.store_id = ?', $store)
            ->where('rv.status_id = ?', Review::STATUS_APPROVED)
            ->where('rv.created_at >= ?', $this->utc($asOf - 90 * SignalMetrics::DAY))
            ->where('rv.created_at < ?', $this->utc($asOf))->limit(self::MAX_REVIEWS + 1));
        if (count($pairs) > self::MAX_REVIEWS) {
            return null;
        }
        if (!$pairs) {
            return [];
        }
        $reviews = array_map('intval', $pairs);
        $votes = [];
        foreach (array_chunk(array_keys($reviews), self::BATCH) as $ids) {
            $rows = $connection->fetchAll($connection->select()->from(
                ['vote' => $this->database->getTableName('rating_option_vote')],
                ['review_id', 'rating_id', 'percent']
            )->joinInner(
                ['rating' => $this->database->getTableName('rating')],
                'rating.rating_id = vote.rating_id AND rating.is_active = 1',
                []
            )->joinInner(
                ['scope' => $this->database->getTableName('rating_store')],
                'scope.rating_id = vote.rating_id',
                []
            )->joinInner(
                ['option' => $this->database->getTableName('rating_option')],
                'option.option_id = vote.option_id AND option.rating_id = vote.rating_id',
                []
            )->where('vote.review_id IN (?)', $ids)->where('scope.store_id = ?', $store)
                ->where('vote.percent BETWEEN 1 AND 100')->limit(self::MAX_VOTES - count($votes) + 1));
            array_push($votes, ...$rows);
            if (count($votes) > self::MAX_VOTES) {
                return null;
            }
        }
        return $this->metrics->ratings($reviews, $votes);
    }

    private function utc(int $time): string
    {
        return gmdate('Y-m-d H:i:s', $time);
    }
}
