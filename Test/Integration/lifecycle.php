<?php

declare(strict_types=1);

use KramKit\ProductLabels\Model\Campaigns;
use KramKit\ProductLabels\Model\Review;
use KramKit\ProductLabels\Model\Storage\Rebuild;
use KramKit\ProductLabels\Model\Transfer;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;

if (PHP_SAPI !== 'cli' || ($argv[1] ?? '') !== '--disposable' || !is_file('app/bootstrap.php') || empty($argv[2])) {
    exit("Run from an isolated Magento root with --disposable SKU [store ID].\n");
}
require 'app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode('adminhtml');
$resource = $om->get(ResourceConnection::class);
$db = $resource->getConnection();
$campaigns = $om->get(Campaigns::class);
$review = $om->get(Review::class);
$transfer = $om->get(Transfer::class);
$store = (int)($argv[3] ?? 1);
$sku = $argv[2];
$key = 'test-' . bin2hex(random_bytes(7));
$context = ['store'=>$store,'group'=>0,'surface'=>'product','selection'=>[],'time'=>time()];
$data = ['name'=>'Lifecycle test','text'=>'Weekend offer','stores'=>[$store],'groups'=>[0],
    'skus'=>[$sku],'priority'=>-90000,'family'=>'lifecycle','position'=>'name'];
$checks = 0;
$check = static function (bool $ok, string $message) use (&$checks): void {
    if (!$ok) {
        throw new RuntimeException($message);
    }
    ++$checks;
};
$reject = static function (callable $execute, string $reason) use ($check): void {
    try {
        $execute();
    } catch (LocalizedException $e) {
        $check(true, $reason);
        return;
    }
    throw new RuntimeException($reason);
};
$compare = static fn ($row) => $review->compare($row['draft'], $row['id'], $context);
$publish = static fn ($row) => $campaigns->action($row['id'], $row['version'], 'publish', 'Reviewer', 0, $compare($row)['token']);
$baseline = $campaigns->active($store);
$db->beginTransaction();
try {
    $row = $campaigns->save($data, 0, 0, 'Editor', $key);
    $id = $row['id'];
    $check($row['status'] === 'draft' && $campaigns->active($store) === $baseline, 'Save changed public output.');
    $until = time() + 86400;
    $dated = ['text' => 'Ends {end_date}', 'end' => $until] + $row['draft'];
    $expected = $om->get(\Magento\Framework\Stdlib\DateTime\TimezoneInterface::class)
        ->scopeDate($store, $until, true)->format('Y-m-d');
    $singleId = (int)$db->fetchOne($db->select()->from($resource->getTableName('catalog_product_entity'), 'entity_id')
        ->where('sku = ?', $sku));
    $singleRule = ['id' => $id] + $dated;
    $single = $om->get(\KramKit\ProductLabels\Model\Facts::class)->load([$singleId], $context, [$singleRule]);
    $decision = $om->get(\KramKit\ProductLabels\Model\Engine::class)->evaluate([$singleRule], $single[$singleId], $context);
    $check(($decision['labels'][0]['text'] ?? '') === 'Ends ' . $expected,
        'Store-local date missing with only a manual campaign on the simple product.');
    $datedPreview = $review->compare($dated, $id, $context, [$sku]);
    $check(($datedPreview['rows'][0]['after'] ?? '') === 'Ends ' . $expected,
        'Simple product did not display its scheduled store-local date.');
    $missing = $review->compare(['end' => 0] + $dated, $id, $context, [$sku]);
    $check(!$missing['shown'], 'A missing end date allowed an unsupported claim.');
    $first = $compare($row);
    $check($first['shown'] === 1 && $first['token'] !== '', 'Initial review failed.');
    $check($review->compare($row['draft'], $id, $context, [$sku])['token'] === '', 'Filtered review allowed publication.');
    $check($review->compare($row['draft'], $id, ['group'=>1] + $context)['shown'] === 0, 'Group isolation failed.');
    $reject(fn () => $campaigns->action($id, 1, 'publish', 'Editor'), 'Missing review was accepted.');
    $second = $review->compare($row['draft'], $id, ['surface' => 'list'] + $context);
    $check($second['token'] !== '', 'Missing second context.');
    $reject(fn () => $review->verify($row, $first['token'] . '.' . $first['token']), 'Duplicate review accepted.');
    $reject(fn () => $review->verify($row, $first['token'] . '.' . str_repeat('0', 64)), 'Missing second review accepted.');
    $published = $campaigns->action($id, 1, 'publish', 'Reviewer', 0, $first['token'] . '.' . $second['token']);
    $check($published['live'] === $row['draft'] && $published['version'] === 2, 'Wrong live revision.');
    $product = (int)$db->fetchOne($db->select()->from($resource->getTableName('catalog_product_entity'), 'entity_id')
        ->where('sku = ?', $sku));
    $candidate = static fn (int $product) => array_column($campaigns->forProducts($store, [$product]), 'revision', 'id')[$id] ?? 0;
    $check($candidate($product) === 2, 'Published SKU missing from the candidate index.');
    $check(!$candidate(0), 'An unrelated product inherited a targeted campaign.');
    $draft = $campaigns->save(['text'=>'Replacement'] + $data, $id, 2, 'Editor');
    $check($draft['live']['text'] === $data['text'], 'Draft changed live text.');
    $reject(fn () => $campaigns->action($id, 3, 'publish', 'Editor', 0, $first['token']), 'Stale review accepted.');
    $replacement = $publish($draft);
    $check($replacement['live']['text'] === 'Replacement', 'Replacement failed.');
    $restored = $campaigns->action($id, 4, 'restore', 'Operator', 1);
    $check($restored['draft']['text'] === 'Weekend offer' && $restored['live']['text'] === 'Replacement',
        'Restore bypassed review.');
    $restored = $publish($restored);
    $check($restored['version'] === 6 && $restored['live']['text'] === 'Weekend offer', 'Restore publication failed.');
    $om->get(Rebuild::class)->execute();
    $check(count($campaigns->active($store)) === count($baseline) + 1, 'Unexpected publication count after rebuild.');
    $check($candidate($product) === 6, 'Candidate rebuild exposed the wrong revision.');
    $paused = $campaigns->action($id, 6, 'pause', 'Operator');
    $check($paused['status'] === 'paused' && $campaigns->active($store) === $baseline, 'Pause failed.');
    $check(!$candidate($product), 'Paused campaign still present.');
    $check(count($campaigns->history($id)) === 7, 'History has a gap.');
    $export = $transfer->export([$id]);
    $check($transfer->import($export, true, 'Editor')['count'] === 0, 'Replay was not idempotent.');
    $document = json_decode($export, true, 64, JSON_THROW_ON_ERROR);
    $document['campaigns'][0]['data']['text'] = 'Upload';
    $file = json_encode($document, JSON_THROW_ON_ERROR);
    $preview = $transfer->import($file, false, 'Editor');
    $check($preview['count'] === 1 && $campaigns->get($id)['version'] === 7, 'Dry run mutated a campaign.');
    $batch = $transfer->import($file, true, 'Editor', $preview['digest']);
    $check($campaigns->get($id)['draft']['text'] === 'Upload', 'Staging failed.');
    $check($transfer->undo($batch['batch'], 'Editor') === 1 && $campaigns->get($id)['draft']['text'] === 'Weekend offer',
        'Batch undo failed.');
    $reject(fn () => $transfer->import($file, true, 'Editor', $preview['digest']), 'Stale import confirmation accepted.');
    $invalid = $document;
    $invalid['campaigns'][] = $invalid['campaigns'][0];
    $reject(fn () => $transfer->import(json_encode($invalid), true, 'Editor'), 'Duplicate key accepted.');
    $reject(fn () => $transfer->import("external_key,sku,operation\n$key,=1,assign", true, 'Editor'),
        'Unsafe CSV cell accepted.');
    $newDocument = $document;
    $newDocument['campaigns'][0]['external_key'] = $key . '-new';
    $newFile = json_encode($newDocument, JSON_THROW_ON_ERROR);
    $created = $transfer->import($newFile, true, 'Editor');
    $newId = $created['batch'][0]['id'];
    $check($transfer->undo($created['batch'], 'Editor') === 1, 'New import undo failed.');
    $check($campaigns->get($newId)['status'] === 'withdrawn', 'Undone import is still a draft.');
    $reject(fn () => $publish($campaigns->get($newId)), 'Withdrawn campaign was published.');
    $again = $transfer->import($newFile, true, 'Editor');
    $check($again['batch'][0]['id'] === $newId && $campaigns->get($newId)['status'] === 'draft',
        'Reimport failed to reuse the withdrawn draft.');
    $check($transfer->undo($again['batch'], 'Editor') === 1, 'Reimport undo failed.');
    $shield = ['start'=>time()+300,'end'=>time()+600] + $data;
    $scheduled = $campaigns->save($shield, $id, 9, 'Editor');
    foreach ([-1=>0,0=>1,299=>1,300=>0] as $offset=>$expected) {
        $result = $review->compare($scheduled['draft'], $id, ['time'=>$shield['start']+$offset] + $context);
        $check($result['shown'] === $expected, 'Incorrect inclusive start or exclusive end.');
    }
    $pair = [];
    foreach (['First', 'Second'] as $n => $name) {
        $other = $campaigns->save(['name' => $name, 'priority' => -90001 - $n] + $data, 0, 0, 'Editor');
        $pair[$other['id']] = $publish($other)['version'];
    }
    $check($campaigns->pauseMany($pair, 'Publisher') === 2 && $campaigns->active($store) === $baseline,
        'Batch pause left a published selection.');
    $reject(fn () => $campaigns->save($data, $id, 7, 'Old editor'), 'Stale edit accepted.');
} finally {
    $db->rollBack();
}
$check($campaigns->active($store) === $baseline && !$db->fetchOne($db->select()
    ->from($resource->getTableName('kramkit_label_campaign'), 'id')->where('external_key = ?', $key)),
    'Rollback left changes.');
echo $checks, " lifecycle checks passed. Fixture rolled back.\n";
