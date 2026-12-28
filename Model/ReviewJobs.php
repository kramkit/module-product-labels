<?php
declare(strict_types=1);

namespace KramKit\ProductLabels\Model;

use KramKit\ProductLabels\Model\Storage\Access;
use KramKit\ProductLabels\Model\Storage\Records;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Lock\LockManagerInterface;
use Psr\Log\LoggerInterface;

class ReviewJobs
{
    public const PAGE_SIZE = 24;
    private const FOREGROUND_LIMIT = 500;
    private const MAX_ATTEMPTS = 3;
    private const JOB_LIFETIME = 1800;
    private const REPORT_LIFETIME = 900;
    private const LATE_AFTER = 300;

    private readonly string $jobTable;
    private readonly string $rowTable;

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Review $reviews,
        private readonly Access $access,
        private readonly Records $records,
        private readonly LockManagerInterface $lock,
        private readonly LoggerInterface $logger
    ) {
        $this->jobTable = $resource->getTableName('kramkit_label_review_job');
        $this->rowTable = $resource->getTableName('kramkit_label_review_row');
    }

    public function workload(int $store): int
    {
        return $this->reviews->workload($store);
    }

    public function isBackground(int $workload): bool
    {
        return $workload > self::FOREGROUND_LIMIT;
    }

    public function start(string $actor, int $id, array $data, array $context, int $workload): array
    {
        [$draft, $context, $record] = $this->reviews->prepare($data, $id, $context);
        $key = 'kk_review_' . substr(hash('sha256', $actor), 0, 20);
        if (!$this->lock->lock($key, 0)) {
            throw new LocalizedException(__('A review request is already being processed. Try again.'));
        }
        $db = $this->resource->getConnection();
        try {
            $db->beginTransaction();
            try {
                $job = [
                    'job_id' => bin2hex(random_bytes(16)), 'actor' => $actor, 'campaign_id' => $id,
                    'campaign_version' => $record['version'] ?? 0, 'stores' => $this->encode($draft['stores']),
                    'draft' => $this->encode($draft), 'context' => $this->encode($context),
                    'status' => 'queued', 'attempts' => 0, 'scanned' => 0, 'workload' => $workload,
                    'created_at' => $this->date(), 'expires_at' => $this->date(self::JOB_LIFETIME)
                ];
                $db->delete($this->jobTable, ['actor = ?' => $actor]);
                $db->insert($this->jobTable, $job);
                $db->commit();
                return $this->progress($job);
            } catch (\Throwable $error) {
                $db->rollBack();
                throw $error;
            }
        } finally {
            $this->lock->unlock($key);
        }
    }

    public function status(string $actor, int $id, string $jobId, int $offset, array $focus = []): array
    {
        $job = $this->owned($actor, $id, $jobId);
        $output = $this->progress($job);
        if ($job['status'] !== 'complete') {
            return $output;
        }
        $db = $this->resource->getConnection();
        $summary = $this->decode($job['summary']);
        $page = $db->select()->from($this->rowTable, ['payload'])->where('job_id = ?', $jobId);
        $focus = Review::focus($focus);
        $summary['filtered_total'] = $summary['total'];
        if ($focus) {
            foreach ($focus as $field => $value) {
                $page->where("JSON_UNQUOTE(JSON_EXTRACT(payload, '$." . $field . "')) = ?", $value);
            }
            $count = (clone $page)->reset(Select::COLUMNS)
                ->columns(['COUNT(*)']);
            $summary['filtered_total'] = (int) $db->fetchOne($count);
            $page->limit(self::PAGE_SIZE, $offset);
        } else {
            $page->where('sequence >= ?', $offset)->limit(self::PAGE_SIZE);
        }
        $rows = $db->fetchCol($page->order('sequence'));
        $summary['rows'] = array_map($this->decode(...), $rows);
        $summary['offset'] = $offset;
        $summary['truncated'] = $summary['filtered_total'] > $offset + count($rows);
        return $output + $summary;
    }

    public function cancel(string $actor, int $id, string $jobId): array
    {
        $job = $this->owned($actor, $id, $jobId, false);
        $this->resource->getConnection()->update($this->jobTable, [
            'status' => 'cancelled', 'draft' => null, 'expires_at' => $this->date(self::REPORT_LIFETIME)
        ], ['job_id = ?' => $jobId, 'status IN (?)' => ['queued', 'running']]);
        return $this->progress($this->owned($actor, $id, $job['job_id'], false));
    }

    public function runNext(): void
    {
        $key = 'kramkit_productlabels_review_worker';
        if (!$this->lock->lock($key, 0)) {
            return;
        }
        try {
            $db = $this->resource->getConnection();
            $expired = $db->fetchCol($db->select()->from($this->jobTable, ['job_id'])
                ->where('expires_at <= ?', $this->date())->order('expires_at')->limit(20));
            if ($expired) {
                $db->delete($this->jobTable, ['job_id IN (?)' => $expired, 'expires_at <= ?' => $this->date()]);
            }
            $job = $db->fetchRow($db->select()->from($this->jobTable)
                ->where('status IN (?)', ['running', 'queued'])->where('expires_at > ?', $this->date())
                ->order(['created_at', 'job_id'])->limit(1));
            if ($job) {
                $this->run($db, $job);
            }
        } finally {
            $this->lock->unlock($key);
        }
    }

    private function run(AdapterInterface $db, array $job): void
    {
        $jobId = $job['job_id'];
        $pending = [
            'job_id = ?' => $jobId, 'status IN (?)' => ['queued', 'running'], 'expires_at > ?' => $this->date()
        ];
        $attempt = (int)$job['attempts'] + 1;
        if ($attempt > self::MAX_ATTEMPTS) {
            $this->fail($db, $pending, 'failed');
            return;
        }
        if (!$db->update($this->jobTable, ['status' => 'running', 'attempts' => $attempt, 'scanned' => 0], $pending)) {
            return;
        }
        try {
            $snapshotAt = gmdate(DATE_ATOM);
            $db->delete($this->rowTable, ['job_id = ?' => $jobId]);
            $draft = $this->decode($job['draft']);
            $context = $this->decode($job['context']);
            $id = (int)$job['campaign_id'];
            $this->record($job);
            $summary = $this->reviews->scan($draft, $id, $context,
                fn (int $scanned, int $first, array $rows): bool => $this->persist($db, $jobId, $scanned, $first, $rows)
            );
            if ($summary !== null) {
                $summary['snapshot_at'] = $snapshotAt;
                $this->finish($db, $job, $draft, $context, $summary);
            }
        } catch (NoSuchEntityException $error) {
            $this->fail($db, $pending, 'stale');
        } catch (\Throwable $error) {
            $this->logger->error('Product Labels background review failed.', ['attempt' => $attempt, 'exception' => $error]);
            if ($attempt >= self::MAX_ATTEMPTS) {
                $this->fail($db, $pending, 'failed');
            } else {
                $db->update($this->jobTable, ['status' => 'queued', 'scanned' => 0], $pending);
            }
        }
    }

    private function persist(AdapterInterface $db, string $jobId, int $scanned, int $first, array $rows): bool
    {
        $db->beginTransaction();
        try {
            $current = $db->update($this->jobTable, ['scanned' => $scanned], [
                'job_id = ?' => $jobId, 'status = ?' => 'running', 'expires_at > ?' => $this->date()
            ]);
            if ($current) {
                foreach (array_chunk($rows, 100, true) as $chunk) {
                    $records = [];
                    foreach ($chunk as $index => $row) {
                        $records[] = ['job_id' => $jobId, 'sequence' => $first + $index, 'payload' => $this->encode($row)];
                    }
                    $db->insertMultiple($this->rowTable, $records);
                }
            }
            $db->commit();
            return (bool)$current;
        } catch (\Throwable $error) {
            $db->rollBack();
            throw $error;
        }
    }

    private function finish(AdapterInterface $db, array $job, array $draft, array $context, array $summary): void
    {
        $id = $job['job_id'];
        $db->beginTransaction();
        try {
            $running = $db->fetchOne($db->select()->from($this->jobTable, ['job_id'])->where('job_id = ?', $id)
                ->where('status = ?', 'running')->where('expires_at > ?', $this->date())->forUpdate(true));
            if ($running) {
                $summary['token'] = $this->reviews->issueToken($this->record($job), $draft, $context, $summary);
                unset($summary['digest'], $summary['rows']);
                $summary['context'] = array_intersect_key($context, array_flip(['store', 'group', 'time', 'surface', 'currency']));
                $summary['checked_at'] = gmdate(DATE_ATOM);
                $db->update($this->jobTable, [
                    'status' => 'complete', 'summary' => $this->encode($summary),
                    'draft' => null, 'expires_at' => $this->date(self::REPORT_LIFETIME)
                ], ['job_id = ?' => $id]);
            }
            $db->commit();
        } catch (\Throwable $error) {
            $db->rollBack();
            throw $error;
        }
    }

    private function fail(AdapterInterface $db, array $where, string $status): void
    {
        $db->update($this->jobTable, [
            'status' => $status, 'draft' => null, 'expires_at' => $this->date(self::REPORT_LIFETIME)
        ], $where);
    }

    private function owned(string $actor, int $id, string $jobId, bool $checkVersion = true): array
    {
        if (!preg_match('/\A[0-9a-f]{32}\z/D', $jobId)) {
            throw new NoSuchEntityException(__('This background review is unavailable. Start a new review.'));
        }
        $db = $this->resource->getConnection();
        $job = $db->fetchRow($db->select()->from($this->jobTable)->where('job_id = ?', $jobId)
            ->where('actor = ?', $actor)->where('campaign_id = ?', $id)->where('expires_at > ?', $this->date()));
        if (!$job) {
            throw new NoSuchEntityException(__('This background review is unavailable. Start a new review.'));
        }
        $context = $this->decode($job['context']);
        $this->access->check(array_unique(array_merge($this->decode($job['stores']), [$context['store']])));
        if ($checkVersion) {
            $this->record($job);
        }
        return $job;
    }

    private function record(array $job): ?array
    {
        $id = (int)$job['campaign_id'];
        $record = $id ? $this->records->get($id) : null;
        if (($record['version'] ?? 0) !== (int)$job['campaign_version']) {
            throw new NoSuchEntityException(__('The campaign changed during the comparison. Reload it and start a new review.'));
        }
        return $record;
    }

    private function progress(array $job): array
    {
        $time = $job['summary'] ?? null;
        $completed = $time ? strtotime($this->decode($time)['checked_at']) : time();
        return [
            'job' => $job['job_id'], 'job_status' => $job['status'], 'attempt' => (int)$job['attempts'],
            'scanned' => (int)$job['scanned'], 'workload' => (int)$job['workload'],
            'late' => $completed - strtotime($job['created_at'] . ' UTC') >= self::LATE_AFTER
        ];
    }

    private function date(int $offset = 0): string
    {
        return gmdate('Y-m-d H:i:s', time() + $offset);
    }

    private function encode(array $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR);
    }

    private function decode(string $value): array
    {
        return json_decode($value, true, 64, JSON_THROW_ON_ERROR);
    }
}
