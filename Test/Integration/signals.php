<?php
declare(strict_types=1);

use KramKit\ProductLabels\Cron\Maintenance;
use KramKit\ProductLabels\Cron\Signals;
use KramKit\ProductLabels\Model\Campaigns;
use KramKit\ProductLabels\Model\Decision\SignalMetrics;
use KramKit\ProductLabels\Model\Decision\SignalSnapshot;
use KramKit\ProductLabels\Model\Engine;
use KramKit\ProductLabels\Model\Facts;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\MutableScopeConfig;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\InventoryReservationsApi\Model\GetReservationsQuantityInterface;
use Magento\InventorySalesApi\Api\Data\SalesChannelInterface;
use Magento\InventorySalesApi\Api\IsProductSalableForRequestedQtyInterface;
use Magento\InventorySalesApi\Api\StockResolverInterface;
use Magento\InventorySalesApi\Model\GetSalableQtyInterface;
use Magento\Review\Model\Review;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

if (PHP_SAPI !== 'cli' || ($argv[1] ?? '') !== '--disposable' || !is_file('app/bootstrap.php') || empty($argv[3])) {
    fwrite(STDERR, "Run from an isolated Magento root with --disposable SKU_A SKU_B [store ID].\n");
    exit(1);
}
require 'app/bootstrap.php';

$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode('adminhtml');
$resource = $om->get(ResourceConnection::class);
$db = $resource->getConnection();
if ($resource->getConnection('sales') !== $db) {
    throw new RuntimeException('Use an isolated Magento store with a shared catalog and sales connection.');
}
$storeId = (int)($argv[4] ?? 1);
$stores = $om->get(StoreManagerInterface::class);
$store = $stores->getStore($storeId);
$stockId = (int)$om->get(StockResolverInterface::class)
    ->execute(SalesChannelInterface::TYPE_WEBSITE, $store->getWebsite()->getCode())->getStockId();
if ($storeId < 1 || $stockId !== 1) {
    throw new RuntimeException('Choose an active test store using Magento Default Stock.');
}
$context = [
    'store' => $storeId, 'group' => 0, 'surface' => 'product', 'selection' => [],
    'currency' => $store->getCurrentCurrencyCode(),
];

$config = $om->get(MutableScopeConfig::class);
$config->setValue('kramkit_productlabels/general/enabled', '1', ScopeInterface::SCOPE_STORE, $storeId);
$config->setValue('catalog/review/active', '1', ScopeInterface::SCOPE_STORE, $storeId);
$om->configure(['preferences' => [ScopeConfigInterface::class => MutableScopeConfig::class]]);

$table = $resource->getTableName(...);
$skuA = $argv[2];
$skuB = $argv[3];
$ids = $db->fetchPairs($db->select()->from($table('catalog_product_entity'), ['sku', 'entity_id'])
    ->where('sku IN (?)', [$skuA, $skuB])->where('type_id = ?', 'simple'));
if (count($ids) !== 2 || !isset($ids[$skuA], $ids[$skuB])) {
    throw new RuntimeException('Provide two distinct disposable simple product SKUs.');
}
$productA = (int)$ids[$skuA];
$productB = (int)$ids[$skuB];
$root = $db->fetchRow($db->select()->from($table('catalog_category_entity'), ['path', 'level', 'attribute_set_id'])
    ->where('entity_id = ?', $store->getRootCategoryId()));
if (!$root) {
    throw new RuntimeException('The fixture store has no catalog root category.');
}

$run = 'signal-test-' . bin2hex(random_bytes(6));
$campaigns = $om->get(Campaigns::class);
$facts = $om->get(Facts::class);
$engine = $om->get(Engine::class);
$snapshot = $om->get(SignalSnapshot::class);
$reservations = $om->get(GetReservationsQuantityInterface::class);
$signalCron = $om->get(Signals::class);
$stockCron = $om->get(Maintenance::class);
$checks = 0;
$check = static function (bool $condition, string $message) use (&$checks): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
    ++$checks;
};
$evaluate = static function (array $campaign, int $productId) use ($facts, $engine, $context): array {
    $scope = $context + ['time' => time()];
    $loaded = $facts->load([$productId], $scope, [$campaign]);
    return $engine->evaluate([$campaign], $loaded[$productId] ?? ['visible' => false], $scope);
};
$show = static function (array $campaign, int $productId) use ($evaluate): bool {
    $labels = $evaluate($campaign, $productId)['labels'];
    return count($labels) === 1 && $labels[0]['text'] === $campaign['text'] && !array_key_exists('signals', $labels[0]);
};
$addOrder = static function (
    int $scope,
    int $productId,
    int $daysAgo,
    int $units,
    string $state = 'complete',
    int $refund = 0
) use ($db, $table, $run): int {
    static $sequence = 0;
    $order = $table('sales_order');
    $items = $table('sales_order_item');
    $created = gmdate('Y-m-d H:i:s', time() - $daysAgo * SignalMetrics::DAY);
    $db->insert($order, [
        'state' => $state, 'status' => $state, 'store_id' => $scope,
        'increment_id' => $run . '-' . ++$sequence, 'created_at' => $created,
    ]);
    $id = (int)$db->lastInsertId($order);
    $db->insert($items, [
        'order_id' => $id, 'store_id' => $scope, 'product_id' => $productId,
        'qty_ordered' => $units, 'qty_invoiced' => $units, 'qty_refunded' => $refund,
        'qty_canceled' => 0, 'created_at' => $created,
    ]);
    return $id;
};
$addReview = static function (
    int $scope,
    int $productId,
    int $status,
    int $entity,
    int $rating,
    int $option
) use ($db, $table): int {
    $review = $table('review');
    $db->insert($review, [
        'created_at' => gmdate('Y-m-d H:i:s', time() - 60), 'entity_id' => $entity,
        'entity_pk_value' => $productId, 'status_id' => $status,
    ]);
    $id = (int)$db->lastInsertId($review);
    $db->insert($table('review_store'), ['review_id' => $id, 'store_id' => $scope]);
    $db->insert($table('rating_option_vote'), [
        'review_id' => $id, 'entity_pk_value' => $productId, 'option_id' => $option,
        'rating_id' => $rating, 'remote_ip' => '127.0.0.1', 'percent' => 100, 'value' => 5,
    ]);
    return $id;
};
$setStock = static function (float $quantity, bool $available) use ($db, $table, $skuA, $productA, $stockId): void {
    // Two units are reserved during the fixture, so physical stock exceeds purchasable stock.
    $quantity += $available ? 2.0 : 0.0;
    $db->update($table('inventory_source_item'), [
        'quantity' => $quantity, 'status' => (int)$available,
    ], ['source_code = ?' => 'default', 'sku = ?' => $skuA]);
    $db->update($table('cataloginventory_stock_status'), [
        'qty' => $quantity, 'stock_status' => (int)$available,
    ], ['stock_id = ?' => $stockId, 'product_id = ?' => $productA]);
    $db->update($table('cataloginventory_stock_item'), [
        'qty' => $quantity, 'is_in_stock' => (int)$available, 'is_qty_decimal' => 1,
        'manage_stock' => 1, 'use_config_manage_stock' => 0, 'backorders' => 0,
        'use_config_backorders' => 0, 'min_qty' => 0, 'use_config_min_qty' => 0,
        'min_sale_qty' => 0.1, 'use_config_min_sale_qty' => 0, 'enable_qty_increments' => 0,
        'use_config_enable_qty_inc' => 0,
    ], ['stock_id = ?' => $stockId, 'product_id = ?' => $productA]);
};

$beforeSignals = $snapshot->load($storeId, [$productA, $productB]);
$beforeReservations = $reservations->execute($skuA, $stockId);
$beforeStock = $db->fetchAll($db->select()->from($table('kramkit_label_stock'))
    ->where('store_id = ?', $storeId)->where('product_id IN (?)', [$productA, $productB])->order('product_id'));
$sourceItem = $db->select()->from($table('inventory_source_item'), ['source_item_id', 'quantity', 'status'])
    ->where('source_code = ?', 'default')->where('sku = ?', $skuA);
$beforeSourceItem = $db->fetchRow($sourceItem);
$db->beginTransaction();
try {
    $categoryTable = $table('catalog_category_entity');
    $db->insert($categoryTable, [
        'attribute_set_id' => $root['attribute_set_id'], 'parent_id' => $store->getRootCategoryId(),
        'path' => $root['path'], 'level' => (int)$root['level'] + 1,
    ]);
    $category = (int)$db->lastInsertId($categoryTable);
    $db->update($categoryTable, ['path' => $root['path'] . '/' . $category], ['entity_id = ?' => $category]);
    $db->insertMultiple($table('catalog_category_product'), [
        ['category_id' => $category, 'product_id' => $productA, 'position' => 0],
        ['category_id' => $category, 'product_id' => $productB, 'position' => 1],
    ]);

    $rules = [];
    foreach (['bestseller', 'trending', 'top_rated', 'sold_out', 'low_stock', 'back_in_stock'] as $recipe) {
        $data = [
            'recipe' => $recipe, 'name' => 'Disposable ' . $recipe, 'text' => 'Fixture ' . $recipe,
            'stores' => [$storeId], 'groups' => [0], 'surfaces' => ['product'],
            'threshold' => $recipe === 'low_stock' ? 3 : 1,
        ];
        if (in_array($recipe, SignalMetrics::RECIPES, true)) {
            $data['categories'] = [$category];
        } else {
            $data['skus'] = [$skuA];
        }
        $saved = $campaigns->save($data, 0, 0, 'Fixture operator', $run . '-' . $recipe);
        $rules[$recipe] = ['id' => $saved['id']] + $saved['draft'];
    }

    $addOrder($storeId, $productA, 10, 2);
    $orderA = $addOrder($storeId, $productA, 2, 8);
    $addOrder($storeId, $productB, 10, 2);
    $orderB = $addOrder($storeId, $productB, 2, 5);
    $addOrder($storeId, $productB, 1, 50, 'canceled');
    $addOrder($storeId, $productB, 1, 50, 'closed', 50);
    $addOrder(0, $productB, 1, 50);

    $entity = (int)$db->fetchOne($db->select()->from($table('review_entity'), ['entity_id'])
        ->where('entity_code = ?', 'product'));
    $ratingEntity = (int)$db->fetchOne($db->select()->from($table('rating_entity'), ['entity_id'])
        ->where('entity_code = ?', 'product'));
    $check($entity > 0 && $ratingEntity > 0, 'Magento review and rating seed entities are required.');
    $ratingTable = $table('rating');
    $db->insert($ratingTable, ['entity_id' => $ratingEntity, 'rating_code' => $run, 'is_active' => 1]);
    $rating = (int)$db->lastInsertId($ratingTable);
    $db->insert($table('rating_store'), ['rating_id' => $rating, 'store_id' => $storeId]);
    $optionTable = $table('rating_option');
    $db->insert($optionTable, ['rating_id' => $rating, 'code' => '5', 'value' => 5, 'position' => 5]);
    $option = (int)$db->lastInsertId($optionTable);
    $reviewA = $addReview($storeId, $productA, Review::STATUS_APPROVED, $entity, $rating, $option);
    $reviewB = $addReview($storeId, $productB, Review::STATUS_PENDING, $entity, $rating, $option);
    $addReview(0, $productB, Review::STATUS_APPROVED, $entity, $rating, $option);

    $signalCron->execute();
    $evidence = $snapshot->load($storeId, [$productA, $productB]);
    $check(!empty($evidence[$productA]['sales_ready']) && !empty($evidence[$productA]['ratings_ready']),
        'Signal cron did not publish both ready sources.');
    foreach (SignalMetrics::RECIPES as $recipe) {
        $check($show($rules[$recipe], $productA), 'Expected a qualifying label for ' . $recipe . '.');
        $check(!$show($rules[$recipe], $productB), 'Unexpected initial B label for ' . $recipe . '.');
    }

    $message = static function (string $recipe, string $window, int $id) use ($evaluate, $rules): ?string {
        $rule = ['signal_window' => $window, 'text' => '{sales_count} in {period_days} days'] + $rules[$recipe];
        return $evaluate($rule, $id)['labels'][0]['text'] ?? null;
    };
    $check($message('bestseller', '7', $productA) === '8 in 7 days', 'Seven-day net sales are incorrect.');
    $check($message('bestseller', '14', $productA) === '10 in 14 days', 'Fourteen-day net sales are incorrect.');
    $check($message('bestseller', '30', $productA) === '10 in 30 days', 'Thirty-day net sales are incorrect.');
    $check($message('trending', '7', $productA) === '8 in 7 days', 'Trend copy did not use the current window.');
    $check($message('trending', '14', $productA) === null, 'Missing prior period allowed a trend claim.');
    $check($message('bestseller', '7', $productB) === null, 'Canceled or fully refunded sales changed the winner.');

    $db->update($table('sales_order_item'), ['qty_refunded' => 3], ['order_id = ?' => $orderA]);
    $signalCron->execute();
    foreach (SignalMetrics::ORDER_RECIPES as $recipe) {
        $check($show($rules[$recipe], $productA) && $show($rules[$recipe], $productB),
            'A tied leader lost first place for ' . $recipe . '.');
    }

    $check($message('bestseller', '7', $productA) === '5 in 7 days', 'Partial refund did not reduce net units.');
    $check($message('bestseller', '14', $productB) === '7 in 14 days', 'Tied net sales did not retain both leaders.');

    $db->update($table('sales_order_item'), ['qty_refunded' => 7], ['order_id = ?' => $orderA]);
    $db->update($table('review'), ['status_id' => Review::STATUS_NOT_APPROVED], ['review_id = ?' => $reviewA]);
    $db->update($table('review'), ['status_id' => Review::STATUS_APPROVED], ['review_id = ?' => $reviewB]);
    $signalCron->execute();
    foreach (SignalMetrics::RECIPES as $recipe) {
        $check(!$show($rules[$recipe], $productA) && $show($rules[$recipe], $productB),
            'Refund or review moderation did not change ' . $recipe . '.');
    }

    $db->update($table('sales_order'), ['state' => 'canceled'], ['entity_id = ?' => $orderB]);
    $signalCron->execute();
    $check($show($rules['bestseller'], $productA) && !$show($rules['bestseller'], $productB),
        'Canceling the retained order did not change the category leader.');
    $check(!$show($rules['trending'], $productA) && !$show($rules['trending'], $productB),
        'A product without positive growth received a trending label.');
    $db->update($table('kramkit_label_signal_state'), ['captured_at' => gmdate('Y-m-d H:i:s', time() - 5401)],
        ['store_id = ?' => $storeId]);
    $check($snapshot->load($storeId, [$productA, $productB]) === [], 'Expired signal snapshot remained readable.');
    $check(!$show($rules['top_rated'], $productB), 'Expired rating evidence produced a label.');

    $check((bool)$beforeSourceItem, 'The fixture SKU has no Default Source item.');
    if ($beforeReservations !== -2.0) {
        $db->insert($table('inventory_reservation'), [
            'stock_id' => $stockId, 'sku' => $skuA, 'quantity' => -2.0 - $beforeReservations,
            'metadata' => json_encode(['event_type' => $run], JSON_THROW_ON_ERROR),
        ]);
    }
    $db->delete($table('kramkit_label_stock'), ['product_id = ?' => $productA, 'store_id = ?' => $storeId]);
    $setStock(0.0, false);
    $stockCron->refreshStock();
    $check($show($rules['sold_out'], $productA) && !$show($rules['back_in_stock'], $productA),
        'Out-of-stock evidence or initial baseline is incorrect.');
    $setStock(2.0, true);
    $stockCron->refreshStock();
    foreach (['low_stock', 'back_in_stock'] as $recipe) {
        $result = $evaluate($rules[$recipe], $productA);
        $check(count($result['labels']) === 1,
            $recipe . ' did not qualify after replenishment (' . $result['trace'][$rules[$recipe]['id']]['reason'] . ').');
    }
    $setStock(0.5, true);
    $requestedQty = $om->get(IsProductSalableForRequestedQtyInterface::class);
    $check($om->get(GetSalableQtyInterface::class)->execute($skuA, $stockId) === 0.5
        && $requestedQty->execute($skuA, $stockId, 0.5)->isSalable()
        && !$requestedQty->execute($skuA, $stockId, 1.0)->isSalable(),
        'Fixture did not establish that Magento can sell a fractional unit.');
    $fractional = $evaluate($rules['sold_out'], $productA);
    $check(!$fractional['labels'] && $fractional['trace'][$rules['sold_out']['id']]['reason'] === 'stock_unknown',
        'A positive fractional quantity was described as sold out.');
} finally {
    $db->rollBack();
}
$check($beforeSignals === $snapshot->load($storeId, [$productA, $productB]), 'Rollback left signal snapshot changes.');
$check($beforeReservations === $reservations->execute($skuA, $stockId), 'Rollback changed native reserved quantity.');
$check($beforeSourceItem === $db->fetchRow($sourceItem), 'Rollback changed source quantity or status.');
$check($beforeStock === $db->fetchAll($db->select()->from($table('kramkit_label_stock'))
    ->where('store_id = ?', $storeId)->where('product_id IN (?)', [$productA, $productB])->order('product_id')),
    'Rollback left stock observation changes.');
$check(!$db->fetchOne($db->select()->from($table('kramkit_label_campaign'), ['id'])->where('external_key LIKE ?', $run . '-%')),
    'Rollback left a campaign.');
$check(!$db->fetchOne($db->select()->from($table('sales_order'), ['entity_id'])->where('increment_id LIKE ?', $run . '-%')),
    'Rollback left an order.');
$check(!$db->fetchOne($db->select()->from($table('review'), ['review_id'])->where('review_id IN (?)', [$reviewA, $reviewB])),
    'Rollback left a review.');
$check(!$db->fetchOne($db->select()->from($categoryTable, ['entity_id'])->where('entity_id = ?', $category)),
    'Rollback left a category.');
echo $checks, " signal and stock checks passed. Fixture rolled back.\n";
