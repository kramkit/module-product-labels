<?php
declare(strict_types=1);

use KramKit\ProductLabels\Model\Campaigns;
use KramKit\ProductLabels\Model\Config;
use KramKit\ProductLabels\Model\Engine;
use KramKit\ProductLabels\Model\Facts;
use KramKit\ProductLabels\Model\Finalizations;
use KramKit\ProductLabels\Model\Review;
use KramKit\ProductLabels\Model\ReviewJobs;
use KramKit\ProductLabels\Model\Storage\Publication;
use KramKit\ProductLabels\Model\Validator;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\InventorySalesApi\Api\Data\SalesChannelInterface;
use Magento\InventorySalesApi\Api\StockResolverInterface;
use Magento\Store\Model\StoreManagerInterface;

if (PHP_SAPI !== 'cli' || ($argv[1] ?? '') !== '--disposable' || !is_file('app/bootstrap.php')) {
    fwrite(STDERR, "Run from a disposable Magento installation with --disposable STORE1,STORE2,STORE3,STORE4"
        . " [--queue] [--finalize --admin=ID].\n");
    exit(1);
}
require 'app/bootstrap.php';

$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$state = $om->get(State::class);
$state->setAreaCode('frontend');
$resource = $om->get(ResourceConnection::class);
$db = $resource->getConnection();
$table = $resource->getTableName(...);
$quoteTable = static fn (string $name): string => $db->quoteIdentifier($table($name));
$queued = in_array('--queue', $argv, true);
$finalize = in_array('--finalize', $argv, true);
$storeIds = array_map('intval', explode(',', $argv[2] ?? '1,5,4,6'));
$storeIds = array_values(array_unique(array_filter($storeIds)));
$stores = $om->get(StoreManagerInterface::class);
$scopes = $stocks = $websites = $currencies = [];
foreach ($storeIds as $id) {
    $store = $stores->getStore($id);
    $scopes[$id] = $store;
    $stocks[$id] = $om->get(StockResolverInterface::class)
        ->execute(SalesChannelInterface::TYPE_WEBSITE, $store->getWebsite()->getCode())->getStockId();
    $websites[$id] = (int)$store->getWebsiteId();
    $currencies[$id] = (string)$store->getCurrentCurrencyCode();
}
$distinctWebsites = array_values(array_unique($websites));
$distinctStocks = array_values(array_unique($stocks));
if (count($scopes) !== 4 || count($distinctWebsites) !== 2 || count($distinctStocks) !== 2
    || $distinctStocks[0] !== 1 || count(array_unique($currencies)) !== 2
) {
    throw new RuntimeException('Provide four store views on two websites with two stocks and two active currencies.');
}
$secondStock = $distinctStocks[1];
if (!$db->isTableExists($table('inventory_stock_' . $secondStock))) {
    throw new RuntimeException('The custom stock index must exist before the benchmark.');
}
$groups = array_map('intval', $db->fetchCol($db->select()->from($table('customer_group'), ['customer_group_id'])
    ->where('customer_group_id IN (?)', [0, 1, 2])));
if (count($groups) !== 3) {
    throw new RuntimeException('Magento groups 0, 1 and 2 are required.');
}
$prefix = 'KKM-' . bin2hex(random_bytes(5)) . '-';
$like = $prefix . '%';
$size = 100000;
$batchSize = 1000;
$firstFamily = 96000;
$familySize = 20;
$firstStore = $storeIds[0];
[$firstWebsite, $secondWebsite] = $distinctWebsites;
$started = hrtime(true);
$publication = $om->get(Publication::class);
$review = $om->get(Review::class);
$facts = $om->get(Facts::class);
$engine = $om->get(Engine::class);
$validator = $om->get(Validator::class);
$add = static function (string $name, array $data) use ($db, $table): int {
    $target = $table($name);
    $db->insert($target, $data);
    return (int)$db->lastInsertId($target);
};
$context = static function (int $store, int $group, string $surface = 'list') use ($currencies): array {
    return ['store' => $store, 'group' => $group, 'time' => time(), 'surface' => $surface,
        'currency' => $currencies[$store], 'selection' => []];
};
$emit = static function (array $row): void {
    echo json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), "\n";
};
$check = static function (bool $ok, string $message): void {
    if (!$ok) {
        throw new RuntimeException($message);
    }
};

if ($finalize) {
    $adminOptions = array_values(array_filter($argv, static fn (string $arg): bool => str_starts_with($arg, '--admin=')));
    $adminId = count($adminOptions) === 1
        ? filter_var(substr($adminOptions[0], 8), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
        : false;
    $check($adminId !== false, 'Specify one active publisher with --admin=ID.');
    $check((bool)$db->fetchOne($db->select()->from($table('admin_user'), ['user_id'])
        ->where('user_id = ?', $adminId)->where('is_active = ?', 1)), 'The benchmark publisher must be an active admin.');
    $check(!$om->get(Config::class)->approval(), 'The disposable finalization benchmark requires approval to be off.');
    $check(array_values(array_count_values($websites)) === [2, 2], 'Provide two store views on each website for finalization.');
    $finalizationTable = $table('kramkit_label_finalization');
    $check($db->isTableExists($finalizationTable), 'Install the finalization schema in the disposable database first.');
    $check(!$db->fetchOne($db->select()->from($finalizationTable, ['job_id'])
        ->where('status IN (?)', ['queued', 'running'])->where('expires_at > ?', gmdate('Y-m-d H:i:s'))->limit(1)),
        'The disposable finalization queue must have no actionable jobs.');
    $publisher = 'admin-' . $adminId;
    $campaigns = $om->get(Campaigns::class);
    $finalizations = $om->get(Finalizations::class);
}

$catalog = $quoteTable('catalog_product_entity');
$productWebsite = $quoteTable('catalog_product_website');
$categoryProduct = $quoteTable('catalog_category_product');
$ordinal = "CAST(SUBSTRING_INDEX(p.sku, '-', -1) AS UNSIGNED)";
$productCount = static fn (): int => (int)$db->fetchOne("SELECT COUNT(*) FROM $catalog WHERE sku LIKE ?", [$like]);
$campaignRowCount = static fn (string $name, array $ids): int => (int)$db->fetchOne(
    $db->select()->from($table($name), ['COUNT(*)'])->where('campaign_id IN (?)', $ids)
);
$initialScope = array_map(static fn (int $id): int => $review->workload($id), $storeIds);
$workloads = $campaignIds = [];
$finalizationCampaignId = 0;
$db->beginTransaction();
try {
    $productEntity = $db->fetchRow($db->select()->from($table('eav_entity_type'), ['entity_type_id', 'default_attribute_set_id'])
        ->where('entity_type_code = ?', 'catalog_product'));
    $categoryEntity = $db->fetchRow($db->select()->from($table('eav_entity_type'), ['default_attribute_set_id'])
        ->where('entity_type_code = ?', 'catalog_category'));
    $rootId = (int)$scopes[$firstStore]->getRootCategoryId();
    $root = $db->fetchRow($db->select()->from($table('catalog_category_entity'), ['path', 'level'])->where('entity_id = ?', $rootId));
    $check((bool)$productEntity && (bool)$categoryEntity && (bool)$root, 'Missing Magento seed metadata.');
    $categoryIds = [];
    for ($i = 0; $i < 100; ++$i) {
        $id = $add('catalog_category_entity', [
            'attribute_set_id' => $categoryEntity['default_attribute_set_id'], 'parent_id' => $rootId,
            'path' => $root['path'], 'level' => (int)$root['level'] + 1, 'position' => 700 + $i,
        ]);
        $db->update($table('catalog_category_entity'), ['path' => $root['path'] . '/' . $id], ['entity_id = ?' => $id]);
        $categoryIds[] = $id;
    }
    $check($categoryIds === range($categoryIds[0], $categoryIds[0] + 99), 'Category ID sequence was interrupted.');

    for ($offset = 0; $offset < $size; $offset += $batchSize) {
        $rows = [];
        for ($i = $offset; $i < min($size, $offset + $batchSize); ++$i) {
            $rows[] = [
                'attribute_set_id' => $productEntity['default_attribute_set_id'], 'sku' => $prefix . sprintf('%06d', $i),
                'type_id' => $i >= $firstFamily && $i % $familySize === 0 ? 'configurable' : 'simple',
            ];
        }
        $db->insertMultiple($table('catalog_product_entity'), $rows);
    }
    $check($productCount() === $size, 'Wrong product count.');
    $db->query("INSERT INTO $productWebsite(product_id, website_id)
        SELECT p.entity_id, ? FROM $catalog p WHERE p.sku LIKE ?", [$firstWebsite, $like]);
    $db->query("INSERT INTO $productWebsite(product_id, website_id)
        SELECT p.entity_id, ? FROM $catalog p WHERE p.sku LIKE ?
        AND IF($ordinal >= $firstFamily, MOD(FLOOR($ordinal / $familySize), 2), MOD($ordinal, 2)) = 0",
        [$secondWebsite, $like]);

    $attributeIds = $db->fetchPairs($db->select()->from($table('eav_attribute'), ['attribute_code', 'attribute_id'])
        ->where('entity_type_id = ?', $productEntity['entity_type_id'])
        ->where('attribute_code IN (?)', ['status', 'visibility', 'name']));
    foreach (['status' => "IF($ordinal >= $firstFamily AND MOD($ordinal, $familySize) = 19,2,1)",
        'visibility' => "IF($ordinal >= $firstFamily AND MOD($ordinal, $familySize) <> 0,1,4)",
        'name' => 'p.sku'] as $code => $expression
    ) {
        $valueTable = $quoteTable('catalog_product_entity_' . ($code === 'name' ? 'varchar' : 'int'));
        $db->query("INSERT INTO $valueTable(attribute_id, store_id, entity_id, value)
            SELECT ?, 0, p.entity_id, $expression FROM $catalog p WHERE p.sku LIKE ?", [$attributeIds[$code], $like]);
    }
    $stockStatus = $quoteTable('cataloginventory_stock_status');
    $db->query("INSERT INTO $stockStatus(product_id, website_id, stock_id, qty, stock_status)
        SELECT p.entity_id, 0, 1, 40, 1 FROM $catalog p WHERE p.sku LIKE ?", [$like]);
    $customIndex = $quoteTable('inventory_stock_' . $secondStock);
    $db->query("INSERT INTO $customIndex(sku, quantity, is_salable)
        SELECT p.sku, 40, 1 FROM $catalog p JOIN $productWebsite w ON w.product_id = p.entity_id
        WHERE p.sku LIKE ? AND w.website_id = ?", [$like, $secondWebsite]);

    $parentCondition = "q.sku = CONCAT(?, LPAD($ordinal - MOD($ordinal,$familySize), 6, '0'))";
    foreach (['catalog_product_super_link' => ['product_id', 'parent_id'],
        'catalog_product_relation' => ['child_id', 'parent_id']] as $link => [$child, $parent]
    ) {
        $linkTable = $quoteTable($link);
        $db->query("INSERT INTO $linkTable($child,$parent)
            SELECT p.entity_id,q.entity_id FROM $catalog p JOIN $catalog q ON $parentCondition
            WHERE p.sku LIKE ? AND $ordinal >= $firstFamily AND MOD($ordinal,$familySize) <> 0", [$prefix, $like]);
    }
    for ($i = 0; $i < 10; ++$i) {
        $db->query("INSERT INTO $categoryProduct(category_id, product_id, position)
            SELECT ? + MOD($ordinal + ?, 100), p.entity_id, 0 FROM $catalog p WHERE p.sku LIKE ?",
            [$categoryIds[0], $i, $like]);
    }
    $memberships = (int)$db->fetchOne("SELECT COUNT(*) FROM $categoryProduct c JOIN $catalog p
        ON p.entity_id = c.product_id WHERE p.sku LIKE ?", [$like]);
    $check($memberships === 1000000, 'Wrong candidate membership count.');
    foreach ($storeIds as $index => $storeId) {
        $workloads[$storeId] = $review->workload($storeId);
        $check($workloads[$storeId] - $initialScope[$index] === ($websites[$storeId] === $firstWebsite ? 100000 : 50000),
            'Wrong catalog scope size.');
    }

    $common = [
        'name' => 'Benchmark campaign', 'text' => 'Benchmark offer', 'family' => 'mixed_fixture',
        'recipe' => 'manual', 'position' => 'price', 'surfaces' => ['list', 'product'], 'stores' => $storeIds,
    ];
    for ($i = 0; $i < 100; ++$i) {
        $target = match ($i) {
            98 => ['skus' => [$prefix . '000000'], 'groups' => [1]],
            99 => ['all_products' => true],
            default => ['categories' => [$categoryIds[$i]]],
        };
        $data = $validator->normalize($target + ['priority' => $i + 10, 'text' => 'Benchmark offer ' . $i] + $common);
        $json = json_encode($data, JSON_THROW_ON_ERROR);
        $id = $add('kramkit_label_campaign', [
            'external_key' => $prefix . 'campaign-' . $i, 'version' => 1, 'status' => 'active', 'draft' => $json,
            'live' => $json, 'live_revision' => 1, 'author' => 'Benchmark fixture', 'updated_at' => gmdate('Y-m-d H:i:s'),
        ]);
        $campaignIds[$id] = true;
        $publication->replace($id, 1, $data);
    }
    foreach ($storeIds as $id) {
        $count = count(array_intersect_key(array_column($publication->active($id), null, 'id'), $campaignIds));
        $check($count === 100, 'Wrong active campaign count for the store.');
    }

    $emit([
        'fixture' => 'mixed', 'mode' => $state->getMode(), 'php' => PHP_VERSION,
        'mysql' => $db->fetchOne('SELECT VERSION()'), 'products' => $size, 'configurable_parents' => 200,
        'unavailable_options' => 200, 'memberships' => $memberships, 'campaigns' => 100, 'stores' => $storeIds,
        'websites' => $websites, 'stocks' => $stocks, 'groups' => $groups, 'currencies' => $currencies,
        'seed_seconds' => round((hrtime(true) - $started) / 1e9, 3),
    ]);

    $seedIds = $db->fetchPairs($db->select()->from($table('catalog_product_entity'), ['sku', 'entity_id'])
        ->where('sku LIKE ?', $like)->order('sku')->limit(44000));
    $firstPage = array_values(array_map('intval', $seedIds));
    $secondPage = array_values(array_map('intval', array_intersect_key(
        $seedIds, array_filter($seedIds, static fn (string $key): bool => (int)substr($key, -6) % 2 === 0, ARRAY_FILTER_USE_KEY)
    )));
    $profiler = $db->getProfiler();
    $read = static function (array $ids, array $scope) use ($publication, $facts, $engine, $campaignIds): int {
        $rules = array_values(array_filter($publication->active($scope['store'], $ids), static fn (array $campaign): bool =>
            isset($campaignIds[$campaign['id']]) && (!$campaign['groups'] || in_array($scope['group'], $campaign['groups'], true))
                && in_array($scope['surface'], $campaign['surfaces'], true)
                && $campaign['start'] <= $scope['time'] && (!$campaign['end'] || $campaign['end'] > $scope['time'])
        ));
        $prepared = $engine->prepare($rules);
        $labels = [];
        foreach ($facts->load($ids, $scope, $rules) as $id => $fact) {
            $labels[$id] = $engine->decide($prepared, $fact, $scope, false)['labels'];
        }
        if (count($labels) !== count($ids) || count(array_filter($labels)) !== count($ids)) {
            throw new RuntimeException('Expected one label on each sampled catalog card.');
        }
        return strlen(json_encode($labels, JSON_THROW_ON_ERROR));
    };

    foreach ($storeIds as $store) {
        $pool = $websites[$store] === $firstWebsite ? $firstPage : $secondPage;
        foreach ([12, 36, 72] as $cards) {
            $samples = [];
            $payload = 0;
            $cold = 0.0;
            for ($i = 0; $i < 221; ++$i) {
                $ids = array_slice($pool, $i * 91, $cards);
                $scope = $context($store, $groups[$i % 3]);
                $before = hrtime(true);
                $payload = $read($ids, $scope);
                $ms = (hrtime(true) - $before) / 1e6;
                if (!$i) {
                    $cold = $ms;
                } elseif ($i > 20) {
                    $samples[] = $ms;
                }
            }
            sort($samples);
            $profiler->setEnabled(true);
            $profiler->clear();
            $read(array_slice($pool, 0, $cards), $context($store, 0));
            $sql = $profiler->getTotalNumQueries();
            $profiler->setEnabled(false);
            $emit([
                'surface' => 'CLI label batch', 'store' => $store, 'cards' => $cards,
                'warmups' => 20, 'samples' => 200, 'clients' => 1, 'sql' => $sql, 'bytes' => $payload,
                'first_ms' => round($cold, 3), 'p50_ms' => round($samples[99], 3),
                'p95_ms' => round($samples[189], 3), 'p99_ms' => round($samples[197], 3),
                'cli_static_target' => $sql <= 2 && ($cards !== 36 || $samples[189] <= 20.0),
            ]);
        }
    }
    foreach ([$firstFamily, $firstFamily + 1, $firstFamily + 19] as $n) {
        $selections[$n] = (int)$db->fetchOne($db->select()->from($table('catalog_product_entity'), ['entity_id'])
            ->where('sku = ?', $prefix . sprintf('%06d', $n)));
    }
    $selectionScope = $context($firstStore, 0, 'product');
    $selectionScope['selection'] = [$selections[$firstFamily] => $selections[$firstFamily + 1]];
    $chosen = $facts->load([$selections[$firstFamily]], $selectionScope, $publication->active($firstStore));
    $check(count($chosen[$selections[$firstFamily]]['variants'] ?? []) === 18
        && !$chosen[$selections[$firstFamily]]['invalid_selection'], 'Available variant count was wrong.');
    $selectionScope['selection'] = [$selections[$firstFamily] => $selections[$firstFamily + 19]];
    $chosen = $facts->load([$selections[$firstFamily]], $selectionScope, $publication->active($firstStore));
    $check(!empty($chosen[$selections[$firstFamily]]['invalid_selection']), 'Disabled combination was accepted.');

    $includes = static fn (int $n): bool => $n % 100 === 0 || $n % 100 >= 91;
    $expected = 0;
    for ($n = 0; $n < $size; ++$n) {
        $option = $n % $familySize;
        if ($n < $firstFamily) {
            $expected += (int)$includes($n);
        } elseif ($option > 0 && $option < 19) {
            $expected += (int)($includes($n) || $includes($n - $option));
        }
    }
    $draft = $validator->normalize([
        'categories' => [$categoryIds[0]], 'priority' => 0, 'text' => 'Mixed review candidate',
        'conditions' => ['field' => 'type', 'op' => 'eq', 'value' => 'simple'],
    ] + $common);
    $beforeReview = hrtime(true);
    if ($queued) {
        $jobTable = $table('kramkit_label_review_job');
        $check(!$db->fetchOne($db->select()->from($jobTable, ['job_id'])->limit(1)),
            'The disposable review queue must be empty.');
        $jobs = $om->get(ReviewJobs::class);
        $actor = $prefix . 'Reviewer';
        $job = $jobs->start($actor, 0, $draft, $context($firstStore, 0), $review->workload($firstStore));
        $jobs->runNext();
        $scan = $jobs->status($actor, 0, $job['job'], 0);
        $check($scan['job_status'] === 'complete', 'The background review did not complete: ' . $scan['job_status']);
        $final = $jobs->status($actor, 0, $job['job'], $scan['total'] - 1);
        $check(count($final['rows']) === 1 && !$final['truncated'], 'Background review final page was incomplete.');
    } else {
        $scan = $review->scan($draft, 0, $context($firstStore, 0) + ['preview' => true], static fn (): bool => true);
    }
    $check($scan['products'] - $initialScope[0] === 100000 && $scan['variants'] >= 3600
        && $scan['shown'] === $expected && $scan['replaced'] === $expected,
        'Full comparison did not match the independent simple and selected-variant count: '
        . json_encode(array_intersect_key($scan, array_flip(['products', 'variants', 'shown', 'replaced'])), JSON_THROW_ON_ERROR));
    $reviewSeconds = (hrtime(true) - $beforeReview) / 1e9;
    $emit([
        'review' => $queued ? 'background comparison' : 'full comparison', 'store' => $firstStore, 'fixture_products' => 100000,
        'decisions' => $scan['total'], 'variants' => $scan['variants'], 'shown' => $scan['shown'],
        'replaced' => $scan['replaced'], 'seconds' => round($reviewSeconds, 3),
        'review_target' => $reviewSeconds <= 300.0,
        'peak_mib' => round(memory_get_peak_usage(true) / 1048576, 1),
    ]);

    if ($finalize) {
        $saved = $campaigns->save($draft, 0, 0, $publisher, $prefix . 'finalization');
        $finalizationCampaignId = $saved['id'];
        $campaignIds[$finalizationCampaignId] = true;
        $version = $saved['version'];
        $check($saved['status'] === 'draft' && $saved['live'] === null && $saved['live_revision'] === 0,
            'Expected a saved, unpublished draft for finalization.');
        $tokens = [];
        foreach ($storeIds as $index => $store) {
            $group = $index % 3;
            $before = hrtime(true);
            $report = $review->compare($saved['draft'], $finalizationCampaignId, $context($store, $group), [], 1);
            $comparisonSeconds = (hrtime(true) - $before) / 1e9;
            $check($report['products'] === $workloads[$store] && $report['shown'] > 0 && $report['token'] !== '',
                'Full comparison did not cover the expected catalog and issue a review token for store ' . $store . '.');
            $tokens[] = $report['token'];
            $emit([
                'review' => 'finalization comparison', 'store' => $store, 'group' => $group,
                'fixture_products' => $workloads[$store] - $initialScope[$index], 'products' => $report['products'],
                'decisions' => $report['total'], 'variants' => $report['variants'], 'shown' => $report['shown'],
                'seconds' => round($comparisonSeconds, 3),
            ]);
        }

        $token = implode('.', $tokens);
        $before = hrtime(true);
        $submission = $finalizations->start($publisher, $finalizationCampaignId, $version, 'publish', $token);
        $submissionMs = (hrtime(true) - $before) / 1e6;
        $jobId = $submission['job'];
        $check($submission['status'] === 'queued' && $jobId !== '', 'Finalization submission did not enqueue a job.');
        $check($campaigns->get($finalizationCampaignId) === $saved
            && $campaignRowCount('kramkit_label_revision', [$finalizationCampaignId]) === 1
            && $campaignRowCount('kramkit_label_publication', [$finalizationCampaignId]) === 0
            && $campaignRowCount('kramkit_label_candidate', [$finalizationCampaignId]) === 0,
            'Submitting finalization changed the campaign or its live state before the worker ran.');
        $duplicate = $finalizations->start($publisher, $finalizationCampaignId, $version, 'publish', $token);
        $check($duplicate['job'] === $jobId && $duplicate['status'] === 'queued'
            && $campaignRowCount('kramkit_label_finalization', [$finalizationCampaignId]) === 1,
            'Duplicate submissions did not return the same queued finalization.');
        $emit([
            'finalization' => 'submission', 'job' => $jobId, 'submission_ms' => round($submissionMs, 3),
            'duplicate_reused_job' => true, 'unpublished' => true,
        ]);

        $before = hrtime(true);
        $finalizations->runNext();
        $workerSeconds = (hrtime(true) - $before) / 1e9;
        $result = $finalizations->status($publisher, $finalizationCampaignId, $jobId);
        $resultVersion = $version + 1;
        $workload = array_sum($workloads);
        $check($result['job'] === $jobId && $result['status'] === 'complete'
            && $result['checked'] === count($storeIds) && $result['contexts'] === count($storeIds)
            && $result['scanned'] === $workload && $result['workload'] === $workload
            && $result['attempts'] === 1 && $result['result_version'] === $resultVersion,
            'Finalization did not complete all four comparisons in one attempt: ' . json_encode($result, JSON_THROW_ON_ERROR));

        $published = $campaigns->get($finalizationCampaignId);
        $history = $campaigns->history($finalizationCampaignId);
        $check($published['status'] === 'active' && $published['version'] === $resultVersion
            && $published['live_revision'] === $resultVersion && $published['live'] === $saved['draft']
            && array_column($history, 'action', 'revision') === [$resultVersion => 'publish', $version => 'save'],
            'Expected exactly one publication revision from the finalization job.');
        $revisions = array_map('intval', $db->fetchPairs($db->select()
            ->from($table('kramkit_label_publication'), ['store_id', 'revision'])
            ->where('campaign_id = ?', $finalizationCampaignId)->order('store_id')));
        $expectedRevisions = array_fill_keys($storeIds, $resultVersion);
        ksort($expectedRevisions);
        $check($revisions === $expectedRevisions, 'The published store revisions did not match the campaign revision.');
        $targets = $saved['draft']['all_products'] ? 0 : count($saved['draft']['skus']) + count($saved['draft']['categories']);
        $candidates = $db->fetchAll($db->select()->from($table('kramkit_label_candidate'), ['store_id', 'revision'])
            ->where('campaign_id = ?', $finalizationCampaignId)->order('store_id'));
        $candidateCounts = [];
        foreach ($candidates as $candidate) {
            $check((int)$candidate['revision'] === $resultVersion, 'A candidate retained an incorrect revision.');
            $store = (int)$candidate['store_id'];
            $candidateCounts[$store] = ($candidateCounts[$store] ?? 0) + 1;
        }
        $check($candidateCounts === ($targets ? array_fill_keys(array_keys($expectedRevisions), $targets) : []),
            'The published candidate counts did not match the targets per store.');
        $check($db->getTransactionLevel() === 1, 'Finalization did not preserve the outer benchmark transaction.');
        $emit(['finalization' => 'worker', 'worker_seconds' => round($workerSeconds, 3)] + $result + [
            'fixture_products' => $workload - array_sum($initialScope), 'store_revisions' => $revisions,
            'candidate_rows' => count($candidates), 'peak_mib' => round(memory_get_peak_usage(true) / 1048576, 1),
        ]);
    }
} finally {
    $db->rollBack();
    $check($productCount() === 0, 'Rollback left fixture products.');
    $check(!$db->fetchOne($db->select()->from($table('kramkit_label_campaign'), ['id'])->where('external_key LIKE ?', $like)),
        'Rollback left fixture campaigns.');
    if ($finalize && $campaignIds) {
        foreach (['kramkit_label_publication', 'kramkit_label_candidate', 'kramkit_label_revision'] as $name) {
            $check($campaignRowCount($name, array_keys($campaignIds)) === 0, 'Rollback left fixture rows in ' . $name . '.');
        }
    }
    if ($finalizationCampaignId) {
        foreach (['kramkit_label_finalization', 'kramkit_label_review'] as $name) {
            $check($campaignRowCount($name, [$finalizationCampaignId]) === 0,
                'Rollback left fixture rows in ' . $name . '.');
        }
    }
}
$emit(['rollback' => 'passed', 'elapsed_seconds' => round((hrtime(true) - $started) / 1e9, 3)]);
