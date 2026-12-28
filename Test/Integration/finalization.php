<?php
declare(strict_types=1);

use KramKit\ProductLabels\Model\Campaigns;
use KramKit\ProductLabels\Model\Finalizations;
use KramKit\ProductLabels\Model\Review;
use KramKit\ProductLabels\Model\Storage\Operator;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\Exception\AuthorizationException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Model\StoreManagerInterface;

$positiveId = static fn (string $value): int|false => filter_var(
    $value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]
);
$publisherId = $positiveId($argv[2] ?? '');
$peerId = $positiveId($argv[3] ?? '');
$storeId = $positiveId($argv[4] ?? '1');
if (PHP_SAPI !== 'cli' || ($argv[1] ?? '') !== '--disposable' || !is_file('app/bootstrap.php')
    || !$publisherId || !$peerId || $publisherId === $peerId || !$storeId || $argc > 5
) {
    fwrite(STDERR, "Run from an isolated Magento root with --disposable PUBLISHER_ADMIN_ID PEER_ADMIN_ID [STORE_ID].\n");
    exit(1);
}
require 'app/bootstrap.php';

$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode('crontab');
$storeManager = $om->get(StoreManagerInterface::class);
$store = $storeManager->getStore($storeId);
$storeManager->setCurrentStore($store);
$resource = $om->get(ResourceConnection::class);
$db = $resource->getConnection();
$table = $resource->getTableName(...);
$jobsTable = $table('kramkit_label_finalization');
$adminTable = $table('admin_user');
$campaigns = $om->get(Campaigns::class);
$review = $om->get(Review::class);
$finalizations = $om->get(Finalizations::class);
$operator = $om->get(Operator::class);
$publisher = 'admin-' . $publisherId;
$peer = 'admin-' . $peerId;

$checks = 0;
$check = static function (bool $ok, string $message) use (&$checks): void {
    if (!$ok) {
        throw new RuntimeException($message);
    }
    ++$checks;
};
$reject = static function (callable $action, string $type, string $message, string $reason = '') use ($check): void {
    try {
        $action();
    } catch (LocalizedException $error) {
        $check($error instanceof $type && str_contains($error->getRawMessage(), $reason),
            $message . ' Received ' . $error->getRawMessage());
        return;
    }
    throw new RuntimeException($message);
};
$check($store->isActive() && (int)$store->getWebsiteId() > 0, 'Choose an active storefront store view.');
$check($db->isTableExists($jobsTable), 'Install the finalization schema before running this suite.');
$check(!$db->fetchOne($db->select()->from($jobsTable, 'job_id')->where('status IN (?)', ['queued', 'running'])
    ->where('expires_at > ?', gmdate('Y-m-d H:i:s'))->limit(1)), 'The finalization queue already has actionable jobs.');
$operator->check($publisher, 'publish', [$storeId]);
$operator->check($peer, 'approve', [$storeId]);

$key = 'finalization-test-' . bin2hex(random_bytes(7));
$sku = strtoupper($key);
$data = [
    'name' => 'Finalization test', 'text' => 'Weekend offer', 'stores' => [$storeId], 'skus' => [$sku],
    'priority' => -1000000, 'family' => $key, 'position' => 'name', 'surfaces' => ['product'],
];
$baseline = $campaigns->active($storeId);
$refresh = static fn () => $db->fetchOne($db->select()->from($table('kramkit_label_page_refresh'), 'refresh_at')
    ->where('store_id = ?', $storeId));
$initialRefresh = $refresh();
$baselineWorkload = $review->workload($storeId);
$adminActive = static fn (int $id): int => (int)$db->fetchOne($db->select()->from($adminTable, 'is_active')
    ->where('user_id = ?', $id));
$compare = static function (array $row, int $group = 0) use ($review, $storeId, $check, $baselineWorkload): string {
    $result = $review->compare($row['draft'], $row['id'], ['store' => $storeId, 'group' => $group, 'surface' => 'product'], [], 1);
    $check($result['products'] === $baselineWorkload + 1 && $result['shown'] === 1 && $result['token'] !== '',
        'A full comparison did not return a review token for the fixture product.');
    return $result['token'];
};
$start = static fn (array $row, string $actor, string $operation, string $token): array =>
    $finalizations->start($actor, $row['id'], $row['version'], $operation, $token);
$jobRow = static fn (array $job): array => (array)$db->fetchRow($db->select()->from($jobsTable)
    ->where('job_id = ?', $job['job']));
$setJob = static function (array $job, array $values) use ($db, $jobsTable, $check): void {
    $check($db->update($jobsTable, $values, ['job_id = ?' => $job['job']]) === 1,
        'The worker state fixture did not update one job.');
};
$ended = static function (array $job, string $actor, string $status, int $attempts) use ($finalizations, $jobRow, $check): array {
    $stored = $jobRow($job);
    $check(($stored['status'] ?? '') === $status && $stored['tickets'] === null,
        "The $status job did not persist its terminal state and erase its tickets.");
    $result = $finalizations->status($actor, (int)$stored['campaign_id'], $job['job']);
    $check($result['status'] === $status && $result['attempts'] === $attempts,
        "The $status job reported unexpected status or attempts.");
    return $result;
};
$noChange = static function (array $row) use ($campaigns, $baseline, $storeId, $check): void {
    $check($campaigns->get($row['id']) === $row && $campaigns->active($storeId) === $baseline,
        'A job changed the draft, approval or publication before completing.');
};

$id = 0;
$db->beginTransaction();
try {
    $entity = $db->fetchRow($db->select()->from($table('eav_entity_type'), ['entity_type_id', 'default_attribute_set_id'])
        ->where('entity_type_code = ?', 'catalog_product'));
    $check((bool)$entity, 'The catalog product entity type is required.');
    $attributes = $db->fetchPairs($db->select()->from($table('eav_attribute'), ['attribute_code', 'attribute_id'])
        ->where('entity_type_id = ?', $entity['entity_type_id'])->where('attribute_code IN (?)', ['name', 'status', 'visibility']));
    $check(count($attributes) === 3, 'The product name, status and visibility attributes are required.');
    $db->insert($table('catalog_product_entity'), [
        'sku' => $sku, 'attribute_set_id' => $entity['default_attribute_set_id'], 'type_id' => 'simple',
    ]);
    $productId = (int)$db->lastInsertId($table('catalog_product_entity'));
    $db->insert($table('catalog_product_website'), ['product_id' => $productId, 'website_id' => (int)$store->getWebsiteId()]);
    foreach (['name' => $sku, 'status' => 1, 'visibility' => 4] as $code => $value) {
        $db->insert($table('catalog_product_entity_' . ($code === 'name' ? 'varchar' : 'int')), [
            'attribute_id' => $attributes[$code], 'store_id' => 0, 'entity_id' => $productId, 'value' => $value,
        ]);
    }

    $draft = $campaigns->save($data, 0, 0, $publisher, $key);
    $id = $draft['id'];
    $first = $compare($draft);
    $second = $compare($draft, 1);
    $job = $start($draft, $peer, 'approve', $first . '.' . $second);
    $stored = $jobRow($job);
    $check($job['status'] === 'queued' && $job['attempts'] === 0 && $job['contexts'] === 2
        && !empty($stored['tickets']) && !str_contains($stored['tickets'], $first) && !str_contains($stored['tickets'], $second),
        'The approval intent was not queued with two protected review tickets.');
    $noChange($draft);
    $duplicate = $start($draft, $peer, 'approve', $second . '.' . $first);
    $check($duplicate['job'] === $job['job'] && $duplicate['status'] === 'queued', 'A duplicate request queued another job.');
    $reject(fn () => $finalizations->status($publisher, $id, $job['job']), NoSuchEntityException::class,
        'An operator could read another operator’s job.');
    $finalizations->cancel($peer, $id, $job['job']);
    $finalizations->runNext();
    $ended($job, $peer, 'cancelled', 0);
    $noChange($draft);

    $job = $start($draft, $peer, 'approve', $compare($draft));
    $check($finalizations->latest($peer, $id)['job'] === $job['job'], 'The editor recovered an older cancelled check.');
    $draft = $campaigns->save(['text' => 'Updated weekend offer'] + $data, $id, $draft['version'], $publisher);
    $ended($job, $peer, 'stale', 0);
    $finalizations->runNext();
    $noChange($draft);

    $job = $start($draft, $peer, 'approve', $compare($draft));
    $setJob($job, ['status' => 'running', 'attempts' => 1]);
    $om->get(\Magento\Framework\Event\ManagerInterface::class)->dispatch(
        'catalog_product_to_website_change', ['products' => [$productId]]
    );
    $ended($job, $peer, 'stale', 1);
    $noChange($draft);

    $job = $start($draft, $peer, 'approve', $compare($draft));
    $where = ['entity_id = ?' => $productId, 'attribute_id = ?' => $attributes['status']];
    $bulk = $om->get(\Magento\Catalog\Model\ResourceModel\Product\Action::class);
    $setJob($job, ['status' => 'running', 'attempts' => 1, 'scanned' => $job['workload']]);
    $bulk->updateAttributes([$productId], ['status' => 2], 0);
    $check((int)$db->fetchOne($db->select()->from($table('catalog_product_entity_int'), 'value')
        ->where('entity_id = ?', $productId)->where('attribute_id = ?', $attributes['status'])
        ->where('store_id = ?', 0)) === 2, 'The bulk update did not disable the reviewed product.');
    $ended($job, $peer, 'stale', 1);
    $bulk->updateAttributes([$productId], ['status' => 1], 0);
    $noChange($draft);

    foreach (['catalog_category_delete_after', 'catalog_product_import_bunch_delete_commit_before'] as $event) {
        $job = $start($draft, $peer, 'approve', $compare($draft));
        $setJob($job, ['status' => 'running', 'attempts' => 1]);
        $listeners = $om->get(\Magento\Framework\Event\ConfigInterface::class)->getObservers($event);
        $handlers = array_filter($listeners, static fn ($entry) =>
            ($entry['instance'] ?? '') === \KramKit\ProductLabels\Observer\InvalidateFinalChecks::class);
        $check(count($handlers) === 1, 'Missing catalog change listener for ' . $event);
        $om->get(reset($handlers)['instance'])->execute(new \Magento\Framework\Event\Observer());
        $ended($job, $peer, 'stale', 1);
        $noChange($draft);
    }

    $job = $start($draft, $peer, 'approve', $compare($draft));
    $db->update($table('catalog_product_entity_int'), ['value' => 2], $where);
    $finalizations->runNext();
    $ended($job, $peer, 'stale', 1);
    $db->update($table('catalog_product_entity_int'), ['value' => 1], $where);
    $noChange($draft);

    $job = $start($draft, $peer, 'approve', $compare($draft));
    $setJob($job, ['expires_at' => gmdate('Y-m-d H:i:s', time() - 60)]);
    $check($finalizations->status($peer, $id, $job['job'])['status'] === 'expired', 'An expired job appeared actionable.');
    $finalizations->runNext();
    $ended($job, $peer, 'expired', 0);
    $noChange($draft);

    $job = $start($draft, $peer, 'approve', $compare($draft));
    $setJob($job, ['status' => 'running', 'attempts' => 3]);
    $finalizations->runNext();
    $ended($job, $peer, 'failed', 3);
    $noChange($draft);

    if (!$operator->check($publisher, 'publish', [$storeId])) {
        $job = $start($draft, $publisher, 'publish', $compare($draft));
        $config = $table('core_config_data');
        $path = 'kramkit_productlabels/general/approval';
        $scope = ['scope = ?' => 'default', 'scope_id = ?' => 0, 'path = ?' => $path];
        $previous = $db->fetchRow($db->select()->from($config)->where('scope = ?', 'default')
            ->where('scope_id = ?', 0)->where('path = ?', $path));
        $db->insertOnDuplicate($config, ['scope' => 'default', 'scope_id' => 0, 'path' => $path, 'value' => '1'], ['value']);
        $finalizations->runNext();
        $ended($job, $publisher, 'stale', 1);
        $noChange($draft);
        if ($previous) {
            $db->update($config, ['value' => $previous['value']], $scope);
        } else {
            $db->delete($config, $scope);
        }
    }

    $job = $start($draft, $peer, 'approve', $compare($draft) . '.' . $compare($draft, 1));
    $setJob($job, ['status' => 'running', 'attempts' => 1, 'checked' => 1, 'scanned' => $job['workload'] + 1]);
    $finalizations->runNext();
    $approval = $ended($job, $peer, 'complete', 2);
    $approved = $campaigns->get($id);
    $check($approval['checked'] === 2 && $approval['scanned'] === 2 * ($baselineWorkload + 1)
        && $approval['scanned'] === $approval['workload'] && $approval['result_version'] === $draft['version'] + 1
        && $approved['version'] === $approval['result_version'] && $approved['approved_by'] === $peer,
        'The worker did not restart the interrupted approval and complete both contexts.');
    $check($approved['live'] === null && $campaigns->active($storeId) === $baseline, 'Approval published the draft.');

    $job = $start($approved, $publisher, 'publish', $compare($approved));
    $check($db->update($adminTable, ['is_active' => 0], ['user_id = ?' => $publisherId]) === 1,
        'The publisher could not be deactivated within the fixture transaction.');
    try {
        $reject(fn () => $operator->check($publisher, 'publish', [$storeId]), AuthorizationException::class,
            'The operator service accepted an inactive publisher.');
        $finalizations->runNext();
    } finally {
        $db->update($adminTable, ['is_active' => 1], ['user_id = ?' => $publisherId]);
    }
    $denied = $ended($job, $publisher, 'denied', 1);
    $check($denied['checked'] === 0 && $denied['scanned'] === 0 && $denied['result_version'] === null,
        'The worker performed review or publication for a revoked publisher.');
    $noChange($approved);

    $token = $compare($approved);
    $job = $start($approved, $publisher, 'publish', $token);
    $check($job['status'] === 'queued', 'The approved draft did not queue for publication.');
    $noChange($approved);
    $finalizations->runNext();
    $result = $ended($job, $publisher, 'complete', 1);
    $published = $campaigns->get($id);
    $version = $approved['version'] + 1;
    $active = array_column($campaigns->forProducts($storeId, [$productId]), null, 'id');
    $check($result['checked'] === 1 && $result['scanned'] === $baselineWorkload + 1 && $result['result_version'] === $version
        && $published['status'] === 'active' && $published['version'] === $version && $published['live_revision'] === $version
        && $published['live'] === $approved['draft'] && ($active[$id]['revision'] ?? 0) === $version,
        'Publication did not activate the reviewed draft and its product candidate at the expected revision.');
    $check($start($approved, $publisher, 'publish', $token)['job'] === $job['job'], 'Repeating a completed request created a job.');
    $finalizations->runNext();
    $check($campaigns->get($id) === $published && array_column($campaigns->history($id), 'action', 'revision') === [
        $version => 'publish', $version - 1 => 'approve', $version - 2 => 'save', $version - 3 => 'save',
    ], 'The publication was repeated or the approval history is incomplete.');

    // Magento marks the outer transaction for rollback after a rejected nested submission.
    $draft = $campaigns->save(['text' => 'Final draft'] + $data, $id, $version, $publisher);
    $token = $compare($draft);
    $reject(fn () => $start($draft, $publisher, 'approve', $token), LocalizedException::class,
        'A draft author could approve their own edit.', 'different operator');
    $check($campaigns->get($id) === $draft && !$draft['approved'] && $draft['live_revision'] === $version,
        'Self-approval changed the draft or its previous publication.');
    $check($db->getTransactionLevel() === 1, 'A finalization did not close its nested transaction.');
} finally {
    $db->rollBack();
    $check(!$db->fetchOne($db->select()->from($table('catalog_product_entity'), 'entity_id')->where('sku = ?', $sku)),
        'Rollback left the fixture product.');
    $check(!$db->fetchOne($db->select()->from($table('kramkit_label_campaign'), 'id')->where('external_key = ?', $key)),
        'Rollback left the fixture campaign.');
    if ($id) {
        foreach (['finalization', 'review', 'revision', 'publication', 'candidate'] as $suffix) {
            $check(!(int)$db->fetchOne($db->select()->from($table('kramkit_label_' . $suffix), ['COUNT(*)'])
                ->where('campaign_id = ?', $id)), 'Rollback left fixture rows in ' . $suffix . '.');
        }
    }
    $check($adminActive($publisherId) === 1 && $campaigns->active($storeId) === $baseline && $refresh() === $initialRefresh,
        'Rollback left a change to the publisher, store publication or scheduled refresh.');
}
echo $checks, " finalization checks passed. Fixture rolled back.\n";
