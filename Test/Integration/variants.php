<?php
declare(strict_types=1);

use KramKit\ProductLabels\Model\Campaigns;
use KramKit\ProductLabels\Model\Config;
use KramKit\ProductLabels\Model\Engine;
use KramKit\ProductLabels\Model\Facts;
use KramKit\ProductLabels\Model\Review;
use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\EntityManager\MetadataPool;
use Magento\InventorySalesApi\Api\Data\SalesChannelInterface;
use Magento\InventorySalesApi\Api\StockResolverInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

if (PHP_SAPI !== 'cli' || ($argv[1] ?? '') !== '--disposable' || !is_file('app/bootstrap.php')) {
    fwrite(STDERR, "Run from an isolated Magento root with --disposable [first store ID] [second store ID].\n");
    exit(1);
}
require 'app/bootstrap.php';

$elapsed = microtime(true);
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode('adminhtml');
$resource = $om->get(ResourceConnection::class);
$db = $resource->getConnection();
$table = $resource->getTableName(...);
$stores = $om->get(StoreManagerInterface::class);
$firstStore = (int)($argv[2] ?? 1);
$secondStore = (int)($argv[3] ?? 2);
$firstWebsite = (int)$stores->getStore($firstStore)->getWebsiteId();
$secondWebsite = (int)$stores->getStore($secondStore)->getWebsiteId();
$linkField = $om->get(MetadataPool::class)->getMetadata(ProductInterface::class)->getLinkField();
if (!$firstWebsite || !$secondWebsite || $firstWebsite === $secondWebsite || $linkField !== 'entity_id') {
    throw new RuntimeException('Choose two test stores on distinct Magento Open Source websites.');
}

$campaigns = $om->get(Campaigns::class);
$review = $om->get(Review::class);
$facts = $om->get(Facts::class);
$engine = $om->get(Engine::class);
$prefix = 'KKV-' . bin2hex(random_bytes(5));
$attributeCode = 'kkv_' . substr($prefix, 4);
$firstParents = 150;
$secondParents = 100;
$sharedParents = 10;
$childrenPerParent = 20;
$checked = 0;
$check = static function (bool $condition, string $message) use (&$checked): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
    ++$checked;
};
$insert = static function (string $name, array $rows) use ($db, $table): void {
    foreach (array_chunk($rows, 1000) as $batch) {
        $db->insertMultiple($table($name), $batch);
    }
};
$add = static function (string $name, array $data) use ($db, $table): int {
    $target = $table($name);
    $db->insert($target, $data);
    return (int)$db->lastInsertId($target);
};
$context = static fn (int $time, int $scope): array => [
    'store' => $scope, 'group' => 0, 'surface' => 'product', 'selection' => [], 'time' => $time,
];
$publish = static function (array $record, array $context) use ($campaigns, $review, $check, $om): array {
    $result = $review->compare($record['draft'], $record['id'], $context, limit: 1);
    $check($result['token'] !== '', 'The fixture promotion did not produce a valid full-review token.');
    if ($om->get(Config::class)->approval()) {
        $record = $campaigns->action($record['id'], $record['version'], 'approve', 'Fixture reviewer', 0, $result['token']);
        $result = $review->compare($record['draft'], $record['id'], $context, limit: 1);
    }
    return $campaigns->action($record['id'], $record['version'], 'publish', 'Fixture publisher', 0, $result['token']);
};
$before = [$campaigns->active($firstStore), $campaigns->active($secondStore)];
$products = $table('catalog_product_entity');
$workload = [$firstStore => $review->workload($firstStore), $secondStore => $review->workload($secondStore)];

$db->beginTransaction();
try {
    $entity = $db->fetchRow($db->select()->from($table('eav_entity_type'), ['entity_type_id', 'default_attribute_set_id'])
        ->where('entity_type_code = ?', 'catalog_product'));
    $entityType = (int)$entity['entity_type_id'];
    $attributeSet = $add('eav_attribute_set', ['entity_type_id' => $entityType, 'attribute_set_name' => $prefix]);
    $group = $add('eav_attribute_group', [
        'attribute_set_id' => $attributeSet, 'attribute_group_name' => 'Fixture', 'attribute_group_code' => 'fixture',
    ]);
    $attribute = $add('eav_attribute', [
        'entity_type_id' => $entityType, 'attribute_code' => $attributeCode, 'backend_type' => 'int',
        'frontend_input' => 'select', 'frontend_label' => 'Fixture choice', 'is_user_defined' => 1,
        'source_model' => Magento\Eav\Model\Entity\Attribute\Source\Table::class,
    ]);
    $db->insert($table('catalog_eav_attribute'), ['attribute_id' => $attribute, 'is_global' => 1, 'is_visible' => 1]);
    $attributes = $db->fetchPairs($db->select()->from($table('eav_attribute'), ['attribute_code', 'attribute_id'])
        ->where('entity_type_id = ?', $entityType)->where('attribute_code IN (?)', ['name', 'price', 'status', 'visibility']));
    $check(count($attributes) === 4, 'Magento catalog EAV metadata is missing.');
    $setAttributes = $db->fetchCol($db->select()->from($table('eav_entity_attribute'), ['attribute_id'])
        ->where('attribute_set_id = ?', (int)$entity['default_attribute_set_id']));
    $setAttributes[] = $attribute;
    $insert('eav_entity_attribute', array_map(static fn ($id): array => [
        'entity_type_id' => $entityType, 'attribute_set_id' => $attributeSet, 'attribute_group_id' => $group,
        'attribute_id' => $id,
    ], $setAttributes));
    $values = [];
    for ($offset = 0; $offset < $childrenPerParent; ++$offset) {
        $option = $add('eav_attribute_option', ['attribute_id' => $attribute, 'sort_order' => $offset]);
        $values[] = $option;
        $db->insert($table('eav_attribute_option_value'), [
            'option_id' => $option, 'store_id' => 0, 'value' => 'Choice ' . ($offset + 1),
        ]);
    }

    $fixtures = [];
    $entityRows = [];
    $parentRows = [];
    for ($family = 0; $family < $firstParents + $secondParents; ++$family) {
        $parentSku = sprintf('%s-P%03d', $prefix, $family);
        $sites = $family < $firstParents ? [$firstWebsite] : [$secondWebsite];
        if ($family < $sharedParents) {
            $sites[] = $secondWebsite;
        }
        $parentRows[$family] = $parentSku;
        $fixtures[$parentSku] = ['parent' => null, 'websites' => $sites, 'choice' => null];
        $entityRows[] = ['attribute_set_id' => $attributeSet, 'type_id' => 'configurable', 'sku' => $parentSku];
        foreach ($values as $offset => $optionId) {
            $sku = sprintf('%s-C%02d', $parentSku, $offset);
            $fixtures[$sku] = ['parent' => $parentSku, 'websites' => $sites, 'choice' => $optionId];
            $entityRows[] = ['attribute_set_id' => $attributeSet, 'type_id' => 'simple', 'sku' => $sku];
        }
    }
    $insert('catalog_product_entity', $entityRows);
    $ids = $db->fetchPairs($db->select()->from($products, ['sku', 'entity_id'])->where('sku LIKE ?', $prefix . '-%'));
    $check(count($ids) === 5250, 'The fixture did not create 250 parents and 5,000 child SKUs.');

    $links = $relations = $super = $websiteRows = $integers = $names = $prices = [];
    foreach ($fixtures as $sku => $record) {
        $id = (int)$ids[$sku];
        $isParent = $record['parent'] === null;
        $values = [(int)$attributes['status'] => 1, (int)$attributes['visibility'] => $isParent ? 4 : 1];
        if (!$isParent) {
            $values[$attribute] = $record['choice'];
            $parentId = (int)$ids[$record['parent']];
            $links[] = ['product_id' => $id, 'parent_id' => $parentId];
            $relations[] = ['parent_id' => $parentId, 'child_id' => $id];
        } else {
            $super[] = ['product_id' => $id, 'attribute_id' => $attribute, 'position' => 0];
        }
        foreach ($values as $attributeId => $value) {
            $integers[] = ['attribute_id' => $attributeId, 'store_id' => 0, 'entity_id' => $id, 'value' => $value];
        }
        foreach ($record['websites'] as $site) {
            $websiteRows[] = ['product_id' => $id, 'website_id' => $site];
        }
        $names[] = ['attribute_id' => $attributes['name'], 'store_id' => 0, 'entity_id' => $id, 'value' => $sku];
        $prices[] = ['attribute_id' => $attributes['price'], 'store_id' => 0, 'entity_id' => $id, 'value' => $isParent ? 0 : 100];
    }
    $insert('catalog_product_website', $websiteRows);
    // Index the fixture on both websites, including stores that hide unavailable products.
    $stocks = $stockByStore = [];
    foreach ([$firstStore => $firstWebsite, $secondStore => $secondWebsite] as $storeId => $websiteId) {
        $website = $stores->getStore($storeId)->getWebsite()->getCode();
        $stockId = (int)$om->get(StockResolverInterface::class)
            ->execute(SalesChannelInterface::TYPE_WEBSITE, $website)->getStockId();
        $stockByStore[$storeId] = $stockId;
        foreach ($fixtures as $sku => $record) {
            if (in_array($websiteId, $record['websites'], true)) {
                $stocks[$stockId][$sku] = $stockId === 1
                    ? ['product_id' => $ids[$sku], 'website_id' => 0, 'stock_id' => 1, 'qty' => 10, 'stock_status' => 1]
                    : ['sku' => $sku, 'quantity' => 10, 'is_salable' => 1];
            }
        }
    }
    foreach ($stocks as $stockId => $rows) {
        $insert($stockId === 1 ? 'cataloginventory_stock_status' : 'inventory_stock_' . $stockId, array_values($rows));
    }
    unset($stocks, $rows);
    $insert('catalog_product_super_link', $links);
    $insert('catalog_product_relation', $relations);
    $insert('catalog_product_super_attribute', $super);
    $insert('catalog_product_entity_int', $integers);
    $insert('catalog_product_entity_varchar', $names);
    $insert('catalog_product_entity_decimal', $prices);
    $check($review->workload($firstStore) - $workload[$firstStore] === 3150, 'Wrong first-website fixture assignment.');
    $check($review->workload($secondStore) - $workload[$secondStore] === 2310, 'Wrong second-website fixture assignment.');
    unset($entityRows, $links, $relations, $super, $websiteRows, $integers, $names, $prices);

    $exclude = $strong = $weak = [];
    foreach (array_slice($parentRows, 0, $firstParents) as $sku) {
        $exclude[] = $sku . '-C00';
        $strong[] = $sku . '-C01';
        $weak[] = $sku . '-C02';
    }
    $now = time();
    $start = $now + 600;
    $end = $start + 3600;
    $common = [
        'stores' => [$firstStore], 'groups' => [0], 'surfaces' => ['product'],
        'variant' => 'selected', 'recipe' => 'manual', 'position' => 'price', 'family' => 'fixture_offer',
    ];
    foreach (['priority' => [$strong, 10], 'clearance' => [$weak, 30]] as $kind => [$skus, $priority]) {
        $record = $campaigns->save([
            'name' => 'Fixture ' . $kind, 'text' => ucfirst($kind) . ' offer', 'skus' => $skus, 'priority' => $priority,
        ] + $common, 0, 0, 'Fixture editor', $prefix . '-' . $kind);
        $incumbent = $publish($record, $context($now, $firstStore));
        if ($kind === 'priority') {
            $strongId = $incumbent['id'];
        }
    }
    $record = $campaigns->save([
        'name' => 'Scheduled fixture offer', 'text' => 'Scheduled offer', 'skus' => $parentRows, 'exclude' => $exclude,
        'priority' => 20, 'start' => $start, 'end' => $end,
    ] + $common, 0, 0, 'Fixture editor', $prefix . '-scheduled');
    $draft = $record['draft'];
    $id = $record['id'];
    $selectedSkus = [];
    $variantCounts = [$firstStore => 0, $secondStore => 0];
    $scan = static function (int $scope, int $instant) use (
        $review, $draft, $id, $context, $prefix, &$selectedSkus, &$variantCounts
    ): array {
        return $review->scan($draft, $id, $context($instant, $scope) + ['preview' => true],
            static function (int $scanned, int $offset, array $rows) use (&$selectedSkus, &$variantCounts, $scope, $prefix): bool {
                foreach ($rows as $row) {
                    if ($row['selected'] && str_starts_with($row['sku'], $prefix . '-')) {
                        $selectedSkus[$row['sku']] = true;
                        ++$variantCounts[$scope];
                    }
                }
                return true;
            });
    };
    $active = $scan($firstStore, $start);
    $other = $scan($secondStore, $start);
    $check($variantCounts === [$firstStore => 3000, $secondStore => 2200] && count($selectedSkus) === 5000,
        'The two-website review did not evaluate all 5,000 distinct variants.');
    $metrics = array_intersect_key($active, array_flip(['eligible', 'shown', 'suppressed', 'added', 'removed', 'replaced']));
    $check($metrics === [
        'eligible' => 2850, 'shown' => 2700, 'suppressed' => 150, 'added' => 2550, 'removed' => 0, 'replaced' => 150,
    ], 'Review counts did not match the fixture population: ' . json_encode($metrics, JSON_THROW_ON_ERROR));
    $check(($active['reasons']['excluded_sku'] ?? 0) === 150 && ($active['reasons']['family'] ?? 0) === 150,
        'The excluded and occupied positions did not give the expected reasons.');
    $check($other['eligible'] === 0 && $other['shown'] === 0 && $other['added'] === 0 && $other['replaced'] === 0,
        'The scheduled campaign crossed into the second website.');

    $inspector = $om->get(\KramKit\ProductLabels\Model\VariantReview::class);
    $familyContext = $context($start, $firstStore);
    $all = $inspector->inspect($draft, $id, $familyContext, $parentRows[0], '', 'all', 0);
    $misses = $inspector->inspect($draft, $id, $familyContext, $parentRows[0], '', 'misses', 0);
    $excluded = $inspector->inspect($draft, $id, $familyContext, $parentRows[0], '-C00', 'misses', 0);
    $check($all['total'] === $childrenPerParent, 'The variant table lost a selectable child.');
    $check($misses['total'] === 2 && $misses['rows'][1]['winner'] === $strongId, 'The losing campaign was not diagnosed.');
    $check($excluded['total'] === 1 && $excluded['rows'][0]['reason'] === 'excluded_sku',
        'The variant search did not isolate the excluded child.');
    $check($all['rows'][2]['before'] === ['Clearance offer'] && $all['rows'][2]['after'] === ['Scheduled offer'],
        'The family table did not show the reviewed change.');

    $published = $publish($record, $context($start, $firstStore));
    $check($published['status'] === 'active' && $published['live']['start'] === $start && $published['live']['end'] === $end,
        'The reviewed schedule did not publish with its original bounds.');
    $next = $db->fetchOne($db->select()->from($table('kramkit_label_publication'), ['next_at'])
        ->where('campaign_id = ?', $id)->where('store_id = ?', $firstStore));
    $check($next === gmdate('Y-m-d H:i:s', $start), 'The published schedule did not persist its next transition.');
    $current = $campaigns->active($firstStore);
    $one = (int)$ids[$parentRows[0]];
    $indexedRules = array_column($campaigns->forProducts($firstStore, [$one]), 'id');
    $check(in_array($strongId, $indexedRules, true) && in_array($id, $indexedRules, true),
        'A parent lookup lost a campaign restricted to a hidden child SKU.');
    $overlap = $campaigns->forProducts($firstStore, [$one, (int)$ids[$parentRows[0] . '-C01']]);
    $check(count(array_keys(array_column($overlap, 'id'), $strongId, true)) === 1,
        'Requesting a parent and its child duplicated a candidate.');
    $otherFamily = (int)$ids[$parentRows[$firstParents]];
    $otherChild = (int)$ids[$parentRows[$firstParents] . '-C01'];
    $check(!in_array($id, array_column($campaigns->active($secondStore), 'id'), true),
        'Publication created a row for the second website.');
    $selection = $context($start, $firstStore);
    $selection['selection'] = [$one => $otherChild, $otherFamily => $otherChild];
    $selection['preview'] = true;
    $forged = $facts->load([$one, $otherFamily], $selection, $current);
    $check(isset($forged[$one]['invalid_selection']) && $forged[$one]['invalid_selection'] && !isset($forged[$otherFamily]),
        'An unrelated or off-website selection received a valid fact.');
    foreach ([
        [-1, '-C02', 'before_start', 'Clearance offer'],
        [0, '-C00', 'excluded_sku', ''],
        [0, '-C01', 'family', 'Priority offer'],
        [0, '-C02', 'matched', 'Scheduled offer'],
        [3599, '-C02', 'matched', 'Scheduled offer'],
        [3600, '-C02', 'ended', 'Clearance offer'],
    ] as [$offset, $suffix, $reason, $text]) {
        $scope = $context($start + $offset, $firstStore);
        $scope['selection'] = [$one => (int)$ids[$parentRows[0] . $suffix]];
        $scope['preview'] = true;
        $fact = $facts->load([$one], $scope, $current)[$one] ?? ['visible' => false];
        $decision = $engine->evaluate($current, $fact, $scope);
        $trace = $decision['trace'][$id] ?? [];
        $check(($trace['reason'] ?? null) === $reason && ($decision['labels'][0]['text'] ?? '') === $text,
            'The published variant did not match its expected schedule, exclusion or priority.');
        if ($reason === 'family') {
            $check($trace['winner'] === $strongId, 'The displaced variant did not report the winning campaign.');
        }
    }

    // A neighboring configurable must never change whether an unindexed card is visible.
    $simpleSku = $parentRows[1] . '-C00';
    $simple = (int)$ids[$simpleSku];
    $indexed = (int)$ids[$parentRows[2]];
    $db->update($table('catalog_product_entity_int'), ['value' => 4], [
        'entity_id = ?' => $simple, 'store_id = ?' => 0, 'attribute_id = ?' => $attributes['visibility'],
    ]);
    foreach ($stockByStore as $storeId => $stockId) {
        if ($stockId === 1) {
            $db->delete($table('cataloginventory_stock_status'), ['product_id IN (?)' => [$one, $simple]]);
        } else {
            $db->delete($table('inventory_stock_' . $stockId), ['sku IN (?)' => [$parentRows[0], $simpleSku]]);
        }
        $showUnavailable = $om->get(ScopeConfigInterface::class)->isSetFlag(
            'cataloginventory/options/show_out_of_stock', ScopeInterface::SCOPE_STORE, $storeId
        );
        foreach (['list', 'product'] as $surface) {
            $scope = ['surface' => $surface, 'preview' => true] + $context($start, $storeId);
            $shouldShow = $surface === 'product' || $showUnavailable;
            foreach ([$one, $simple] as $missing) {
                $single = $facts->load([$missing], $scope, $current);
                $mixed = $facts->load([$indexed, $missing], $scope, $current);
                $check(isset($mixed[$indexed]) && isset($single[$missing]) === $shouldShow
                    && isset($mixed[$missing]) === $shouldShow,
                    'Stock-index visibility changed with the composition of the ' . $surface . ' batch.');
            }
        }
    }
} finally {
    $db->rollBack();
}
$check(!$db->fetchOne($db->select()->from($products, ['entity_id'])->where('sku LIKE ?', $prefix . '-%')),
    'Rollback left a fixture product.');
$check(!$db->fetchOne($db->select()->from($table('eav_attribute'), ['attribute_id'])->where('attribute_code = ?', $attributeCode)),
    'Rollback left the fixture attribute.');
$check(!$db->fetchOne($db->select()->from($table('eav_attribute_set'), ['attribute_set_id'])
    ->where('attribute_set_name = ?', $prefix)), 'Rollback left the fixture attribute set.');
$check(!$db->fetchOne($db->select()->from($table('kramkit_label_campaign'), ['id'])->where('external_key LIKE ?', $prefix . '-%')),
    'Rollback left a fixture campaign.');
$check($before === [$campaigns->active($firstStore), $campaigns->active($secondStore)],
    'Rollback changed a website publication.');
echo $checked, ' checks passed across 5,000 child SKUs. Fixture rolled back in ',
    number_format(microtime(true) - $elapsed, 2), " s.\n";
