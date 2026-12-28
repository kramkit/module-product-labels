<?php
declare(strict_types=1);

use KramKit\ProductLabels\Model\{ReviewJobs, Review, Engine, Facts, Validator};
use KramKit\ProductLabels\Model\Storage\Publication;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\State;
use Magento\Framework\App\ResourceConnection;

if (PHP_SAPI !== 'cli' || ($argv[1] ?? '') !== '--disposable-empty-catalog' || !is_file('app/bootstrap.php')) {
    exit("Run from the root of an empty test installation with --disposable-empty-catalog.\n");
}
require 'app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode('frontend');
$resource = $om->get(ResourceConnection::class);
$db = $resource->getConnection();
if ($resource->getTableName('catalog_product_entity') !== 'catalog_product_entity'
    || $db->fetchOne('SELECT COUNT(*) FROM catalog_product_entity')
    || $db->fetchOne('SELECT COUNT(*) FROM kramkit_label_campaign')
    || (int)$db->fetchOne('SELECT COUNT(*) FROM catalog_category_entity') > 2
) {
    throw new RuntimeException('This fixture requires a clean, unprefixed test database.');
}
$publication = $om->get(Publication::class);
$review = $om->get(Review::class);
$engine = $om->get(Engine::class);
$facts = $om->get(Facts::class);
$validator = $om->get(Validator::class);
$context = ['store'=>1,'time'=>time(),'group'=>0,'surface'=>'list','currency'=>'USD','selection'=>[]];
$size = 100000;
$db->beginTransaction();
try {
    $started = microtime(true);
    $base = ['name'=>'Outdoor collection', 'text'=>'Member pick', 'recipe'=>'manual', 'family'=>'feature',
        'position'=>'top-start','stores'=>[1], 'groups'=>[0], 'surfaces'=>['list']];
    for ($i = 0; $i < 100; $i++) {
        $category = $i + 10;
        $db->insert('catalog_category_entity', ['entity_id'=>$category,'attribute_set_id'=>3,'parent_id'=>2,
            'path'=>'1/2/'.$category,'position'=>$i,'level'=>2,'children_count'=>0]);
        $publication->replace($i + 1, 1, $validator->normalize(
            ['text'=>'Collection '.($i + 1),'categories'=>[$category],'priority'=>$i + 1] + $base
        ));
    }
    for ($i = 1; $i <= $size; $i += 1000) {
        $rows = [];
        for ($n = $i; $n < $i + 1000; $n++) {
            $rows[] = ['entity_id'=>$n,'attribute_set_id'=>4,'type_id'=>'simple','sku'=>'TEST-'.$n];
        }
        $db->insertMultiple('catalog_product_entity', $rows);
    }
    $db->query('INSERT INTO catalog_product_website(product_id,website_id) SELECT entity_id,1 FROM catalog_product_entity');
    $db->query('INSERT INTO cataloginventory_stock_status(product_id,website_id,stock_id,qty,stock_status)
        SELECT entity_id,0,1,40,1 FROM catalog_product_entity');
    foreach (['status'=>1,'visibility'=>4,'name'=>'Pack'] as $code=>$value) {
        $table = $code === 'name' ? 'varchar' : 'int';
        $db->query("INSERT INTO catalog_product_entity_$table(attribute_id,store_id,entity_id,value)
            SELECT a.attribute_id,0,p.entity_id,? FROM catalog_product_entity p CROSS JOIN eav_attribute a
            WHERE a.attribute_code=? AND a.entity_type_id=4", [$value,$code]);
    }
    for ($i = 0; $i < 10; $i++) {
        $db->query('INSERT INTO catalog_category_product(category_id,product_id,position)
            SELECT MOD(entity_id + ?,100)+10,entity_id,0 FROM catalog_product_entity', [$i]);
    }
    echo "Fixture ready in ", round(microtime(true)-$started,2), " s\n";
    $profiler = $db->getProfiler();
    $batch = function (array $ids) use ($publication, $facts, $context, $engine): int {
        $rules = $publication->active(1, $ids);
        $plan = $engine->prepare($rules);
        $count = 0;
        foreach ($facts->load($ids, $context, $rules) as $fact) {
            $count += count($engine->decide($plan, $fact, $context, false)['labels']);
        }
        return $count;
    };
    foreach ([12,36,72] as $count) {
        $samples = [];
        for ($i = 0; $i < 220; $i++) {
            $ids = range(1 + $i * 100, $count + $i * 100);
            $start = hrtime(true);
            $shown = $batch($ids);
            if ($shown !== $count) {
                throw new RuntimeException("Expected $count labels, got $shown");
            }
            if ($i >= 20) {
                $samples[] = (hrtime(true) - $start) / 1000000;
            }
        }
        sort($samples);
        $profiler->setEnabled(true);
        $profiler->clear();
        $batch(range(10001,10000+$count));
        $sql = $profiler->getTotalNumQueries();
        $profiler->setEnabled(false);
        printf("%d cards: %d SQL, p50 %.3f ms, p95 %.3f ms, p99 %.3f ms\n",
            $count,$sql,$samples[99],$samples[189],$samples[197]);
    }
    if (in_array('--review', $argv, true)) {
        $start = microtime(true);
        $report = $review->compare(['priority'=>0,'categories'=>[10]] + $base,0,$context);
        printf("Full review: %d products, %d shown, %d replaced in %.3f s\n",
            $report['total'],$report['shown'],$report['replaced'],microtime(true)-$start);
        if ($report['total'] !== $size || $report['shown'] !== 10000 || $report['replaced'] !== 10000) {
            throw new RuntimeException('Unexpected category coverage.');
        }
    }
    if (in_array('--queue', $argv, true)) {
        $jobs = $om->get(ReviewJobs::class);
        if ($db->fetchOne('SELECT COUNT(*) FROM kramkit_label_review_job')) {
            throw new RuntimeException('The test queue must be empty.');
        }
        $actor = 'Load test';
        $submit = static fn () => $jobs->start($actor, 0, ['priority'=>0,'categories'=>[10]] + $base, $context, $size);
        $first = $submit();
        if ($jobs->cancel($actor, 0, $first['job'])['job_status'] !== 'cancelled') {
            throw new RuntimeException('Failed to cancel pending comparison.');
        }
        $queued = $submit();
        try {
            $jobs->status('Different user', 0, $queued['job'], 0);
            throw new RuntimeException('Another operator read the comparison.');
        } catch (\Magento\Framework\Exception\NoSuchEntityException $e) {
            // Correctly isolated.
        }
        $start = microtime(true);
        $jobs->runNext();
        $report = $jobs->status($actor, 0, $queued['job'], 99984);
        if ($report['job_status'] !== 'complete' || $report['total'] !== $size || $report['shown'] !== 10000
            || $report['replaced'] !== 10000 || count($report['rows']) !== 16 || $report['truncated']
            || $report['rows'][0]['id'] !== 99985
        ) {
            throw new RuntimeException('Unexpected job status or pagination: ' . $report['job_status']);
        }
        printf("Queue: cancellation, isolation, %d decisions and final page passed in %.3f s\n",
            $report['total'], microtime(true) - $start);
    }
    echo "Peak PHP memory ",round(memory_get_peak_usage(true)/1048576, 1)," MiB\n";
} finally {
    $db->rollBack();
}
if ($db->fetchOne('SELECT COUNT(*) FROM catalog_product_entity')) {
    throw new RuntimeException('Fixture rollback failed.');
}
echo "Fixture rolled back.\n";
