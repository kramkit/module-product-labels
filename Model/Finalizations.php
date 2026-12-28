<?php
declare(strict_types=1);

namespace KramKit\ProductLabels\Model;

use KramKit\ProductLabels\Model\Storage\Operator;
use KramKit\ProductLabels\Model\Storage\Records;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Exception\AuthorizationException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Lock\LockManagerInterface;
use Psr\Log\LoggerInterface;

/** Final validation is a durable intent. Only the worker may apply a queued action. */
class Finalizations
{
    private const ACTIVE = ['queued', 'running'];
    private const MAX_ATTEMPTS = 3;
    private const WORKER = 'kramkit_labels_finalize';
    private readonly string $table;

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Campaigns $campaigns,
        private readonly Records $records,
        private readonly Review $review,
        private readonly Operator $operator,
        private readonly EncryptorInterface $encryptor,
        private readonly LockManagerInterface $lock,
        private readonly LoggerInterface $logger
    ) {
        $this->table = $resource->getTableName('kramkit_label_finalization');
    }

    public function start(string $actor, int $id, int $version, string $operation, string $token): array
    {
        if (!in_array($operation, ['publish', 'approve'], true) || $id < 1 || $version < 1 || strlen($token) > 259) {
            throw new LocalizedException(__('Choose a saved campaign and a valid action.'));
        }
        $tokens = explode('.', $token);
        sort($tokens, SORT_STRING);
        $token = implode('.', $tokens);
        $key = hash('sha256', implode('|', [$actor, $id, $version, $operation, $token]));
        $db = $this->resource->getConnection();
        $db->beginTransaction();
        try {
            // Serialize submissions on the existing campaign, including retries after a lost response.
            $row = $this->records->get($id, true);
            $existing = $db->fetchRow($db->select()->from($this->table)->where('request_key = ?', $key));
            if ($existing) {
                $this->authorize($existing, $row);
                $result = $this->output($existing);
            } else {
                $tickets = $this->review->tickets($row, $token);
                $stores = $this->stores($row);
                $workload = 0;
                foreach ($tickets as $ticket) {
                    [$scope] = json_decode($ticket['context'], true, 64, JSON_THROW_ON_ERROR);
                    $stores[] = (int)$scope['store'];
                    // Old tickets can survive an upgrade for up to fifteen minutes.
                    $workload += (int)($ticket['products'] ?? $this->review->workload((int)$scope['store']));
                }
                $stores = array_values(array_unique($stores));
                $approval = $this->operator->check($actor, $operation, $stores);
                $this->validate($row, $version, $operation, $actor, $approval);
                if ($db->fetchOne($db->select()->from($this->table, 'job_id')
                    ->where('campaign_id = ?', $id)->where('status IN (?)', self::ACTIVE)
                    ->where('expires_at > ?', $this->now())->limit(1))
                ) {
                    throw new LocalizedException(__('This campaign already has a pending approval or publication.'));
                }
                $job = [
                    'job_id' => bin2hex(random_bytes(16)), 'request_key' => $key, 'actor' => $actor,
                    'operation' => $operation, 'campaign_id' => $id, 'campaign_version' => $version,
                    'result_version' => null, 'status' => 'queued', 'attempts' => 0,
                    'stores' => json_encode($stores, JSON_THROW_ON_ERROR),
                    'tickets' => $this->encryptor->encrypt($token),
                    'contexts' => count($tickets), 'checked' => 0, 'scanned' => 0, 'workload' => $workload,
                    'created_at' => $this->now(), 'updated_at' => $this->now(),
                    'expires_at' => min(array_column($tickets, 'expires_at')),
                ];
                $db->insert($this->table, $job);
                $result = $this->output($job);
            }
            $db->commit();
            return $result;
        } catch (\Throwable $error) {
            $db->rollBack();
            throw $error;
        }
    }

    public function latest(string $actor, int $id): array
    {
        $job = $this->owned($actor, $id, null);
        return $job ? $this->output($job) : [];
    }

    public function status(string $actor, int $id, string $jobId): array
    {
        return $this->output($this->owned($actor, $id, $jobId));
    }

    public function cancel(string $actor, int $id, string $jobId): array
    {
        $this->owned($actor, $id, $jobId);
        $this->resource->getConnection()->update($this->table, $this->ended('cancelled'), [
            'job_id = ?' => $jobId, 'status IN (?)' => self::ACTIVE, 'expires_at > ?' => $this->now(),
        ]);
        return $this->status($actor, $id, $jobId);
    }

    public function runNext(): void
    {
        if (!$this->lock->lock(self::WORKER, 0)) {
            return;
        }
        try {
            $db = $this->resource->getConnection();
            $db->update($this->table, $this->ended('expired'), [
                'status IN (?)' => self::ACTIVE, 'expires_at <= ?' => $this->now(),
            ]);
            $db->delete($this->table, ['expires_at < ?' => gmdate('Y-m-d H:i:s', time() - 86400)]);
            // A running row with no worker lock survived a process interruption. Start it over.
            $job = $db->fetchRow($db->select()->from($this->table)->where('status IN (?)', self::ACTIVE)
                ->where('expires_at > ?', $this->now())->order(['created_at', 'job_id'])->limit(1));
            if ($job) {
                $this->run($job);
            }
        } finally {
            $this->lock->unlock(self::WORKER);
        }
    }

    private function run(array $job): void
    {
        $db = $this->resource->getConnection();
        $pending = ['job_id = ?' => $job['job_id'], 'attempts = ?' => (int)$job['attempts'],
            'status IN (?)' => self::ACTIVE];
        $attempt = (int)$job['attempts'] + 1;
        if ($attempt > self::MAX_ATTEMPTS) {
            $db->update($this->table, $this->ended('failed'), $pending);
            return;
        }
        if (!$db->update($this->table, [
            'status' => 'running', 'attempts' => $attempt, 'checked' => 0, 'scanned' => 0,
            'updated_at' => $this->now(),
        ], $pending)) {
            return;
        }
        $running = ['job_id = ?' => $job['job_id'], 'attempts = ?' => $attempt, 'status = ?' => 'running'];
        try {
            $id = (int)$job['campaign_id'];
            $version = (int)$job['campaign_version'];
            $row = $this->records->get($id);
            $approval = $this->authorize($job, $row);
            $this->validate($row, $version, $job['operation'], $job['actor'], $approval);
            $token = $this->encryptor->decrypt($job['tickets']);
            $stores = json_decode($job['stores'], true, 64, JSON_THROW_ON_ERROR);
            $baseline = $this->published($stores);
            $last = 0;
            $done = 0;
            $progress = function (int $checked, int $scanned) use ($db, $running, &$last, &$done): void {
                $tick = hrtime(true);
                if ($checked === $done && $tick - $last < 500000000) {
                    return;
                }
                $last = $tick;
                $done = $checked;
                if (!$db->update($this->table, [
                    'scanned' => $scanned, 'checked' => $checked, 'updated_at' => $this->now(),
                ], $running + ['expires_at > ?' => $this->now()])) {
                    throw new LocalizedException(__('The action was stopped. Refresh the review before trying again.'));
                }
            };
            $apply = function (array $current) use ($db, $running, $job, $stores, $baseline, $version, $token): void {
                $approval = $this->authorize($job, $current);
                $this->validate($current, $version, $job['operation'], $job['actor'], $approval);
                $this->review->tickets($current, $token);
                if ($baseline !== $this->published($stores, true)) {
                    throw new LocalizedException(__('Published labels changed. Review this draft again.'));
                }
                // A concurrent cancellation either wins this update or sees the committed result.
                $changed = $db->update($this->table, $this->ended('complete') + [
                    'result_version' => $version + 1,
                ], $running + ['expires_at > ?' => $this->now(), 'checked = ?' => (int)$job['contexts']]);
                if (!$changed) {
                    throw new LocalizedException(__('The final check is no longer valid.'));
                }
            };
            $this->campaigns->applyAction($id, $version, $job['operation'], $job['actor'], 0, $token, $progress, $apply);
            return;
        } catch (AuthorizationException $error) {
            $status = 'denied';
        } catch (LocalizedException $error) {
            $status = 'stale';
        } catch (\Throwable $error) {
            $this->logger->error('Product Labels could not complete a campaign action.', [
                'campaign' => (int)$job['campaign_id'], 'attempt' => $attempt, 'error_type' => $error::class,
            ]);
            $status = $attempt >= self::MAX_ATTEMPTS ? 'failed' : 'queued';
        }
        if ($job['expires_at'] <= $this->now()) {
            $status = 'expired';
        }
        $db->update($this->table, $status === 'queued'
            ? ['status' => 'queued', 'scanned' => 0, 'checked' => 0, 'updated_at' => $this->now()]
            : $this->ended($status), $running);
    }

    private function published(array $stores, bool $lock = false): array
    {
        $db = $this->resource->getConnection();
        return $db->fetchAll($db->select()->from($this->resource->getTableName('kramkit_label_publication'),
            ['store_id', 'campaign_id', 'revision'])->where('store_id IN (?)', $stores)
            ->order(['store_id', 'campaign_id'])->forUpdate($lock));
    }

    private function owned(string $actor, int $id, ?string $jobId): array
    {
        $db = $this->resource->getConnection();
        $query = $db->select()->from($this->table)->where('actor = ?', $actor)->where('campaign_id = ?', $id);
        if ($jobId !== null) {
            if (!preg_match('/\A[0-9a-f]{32}\z/', $jobId)) {
                throw new NoSuchEntityException(__('The requested campaign action is unavailable.'));
            }
            $query->where('job_id = ?', $jobId);
        }
        $job = $db->fetchRow($query->order('sequence DESC')->limit(1));
        if (!$job) {
            if ($jobId === null) {
                return [];
            }
            throw new NoSuchEntityException(__('The requested campaign action is unavailable.'));
        }
        try {
            $this->authorize($job, $this->records->get($id));
        } catch (AuthorizationException $error) {
            if ($jobId === null) {
                return [];
            }
            throw $error;
        }
        return $job;
    }

    private function authorize(array $job, array $row): bool
    {
        $stores = json_decode($job['stores'], true, 64, JSON_THROW_ON_ERROR);
        return $this->operator->check(
            $job['actor'], $job['operation'], array_unique(array_merge($stores, $this->stores($row)))
        );
    }

    private function stores(array $row): array
    {
        return array_merge($row['draft']['stores'], $row['live']['stores'] ?? []);
    }

    private function validate(array $row, int $version, string $operation, string $actor, bool $approval): void
    {
        if ($row['version'] !== $version || $row['status'] === 'withdrawn') {
            throw new LocalizedException(__('This draft changed. Review the current revision.'));
        }
        if ($operation === 'approve' && $row['author'] === $actor) {
            throw new LocalizedException(__('A different operator must approve this draft.'));
        }
        if ($operation === 'publish' && $approval
            && (!$row['approved'] || $row['approved_by'] === $row['author'])
        ) {
            throw new LocalizedException(__('Ask another operator to approve this revision first.'));
        }
        if ($row['draft']['end'] && $row['draft']['end'] <= time()) {
            throw new LocalizedException(__('This campaign has ended. Update the schedule before publishing.'));
        }
    }

    private function ended(string $status): array
    {
        return ['status' => $status, 'tickets' => null, 'updated_at' => $this->now()];
    }

    private function output(array $job): array
    {
        $status = $job['status'];
        if (in_array($status, self::ACTIVE, true) && $job['expires_at'] <= $this->now()) {
            $status = 'expired';
        }
        return [
            'job' => $job['job_id'], 'operation' => $job['operation'], 'status' => $status,
            'version' => (int)$job['campaign_version'],
            'result_version' => $job['result_version'] === null ? null : (int)$job['result_version'],
            'contexts' => (int)$job['contexts'], 'checked' => (int)$job['checked'],
            'scanned' => (int)$job['scanned'], 'workload' => (int)$job['workload'],
            'attempts' => (int)$job['attempts'], 'updated_at' => $job['updated_at'],
        ];
    }

    private function now(): string
    {
        return gmdate('Y-m-d H:i:s');
    }
}
