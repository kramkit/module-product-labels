<?php

declare(strict_types=1);

namespace KramKit\ProductLabels\Model;

use KramKit\ProductLabels\Model\Storage\Access;
use KramKit\ProductLabels\Model\Storage\Publication;
use KramKit\ProductLabels\Model\Storage\Records;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;

class Campaigns
{
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Records $records,
        private readonly Publication $publication,
        private readonly Validator $validator,
        private readonly Access $access,
        private readonly Review $review,
        private readonly Storage\PageTags $tags,
        private readonly Config $config
    ) {
    }

    public function active(int $store): array
    {
        return $this->publication->active($store);
    }

    public function forProducts(int $store, array $productIds): array
    {
        return $this->publication->active($store, $productIds);
    }

    public function list(): array
    {
        $db = $this->resource->getConnection();
        $rows = $db->fetchAll($db->select()->from($this->resource->getTableName('kramkit_label_campaign'))
            ->order(['updated_at DESC', 'id DESC']));
        return array_values(array_filter(array_map($this->records->read(...), $rows)));
    }

    public function get(int $id): array
    {
        return $this->records->get($id);
    }

    public function history(int $id): array
    {
        $this->get($id);
        $db = $this->resource->getConnection();
        $rows = $db->fetchAll($db->select()->from($this->resource->getTableName('kramkit_label_revision'))
            ->where('campaign_id = ?', $id)->order('revision DESC'));
        $history = [];
        foreach ($rows as $row) {
            $row['data'] = json_decode($row['data'], true, 64, JSON_THROW_ON_ERROR);
            $row['revision'] = (int)$row['revision'];
            if ($this->access->allows($row['data']['stores'])) {
                $history[] = $row;
            }
        }
        return $history;
    }

    public function save(array $data, int $id, int $version, string $actor, string $externalKey = ''): array
    {
        $draft = $this->validator->normalize($data);
        $this->records->checkScope($draft);
        if ($externalKey !== '' && !preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9_.-]{0,99}\z/D', $externalKey)) {
            throw new LocalizedException(__('Enter a valid campaign key.'));
        }
        return $this->write($id, $version, $actor, 'save', function (array $row) use ($draft, $actor, $id, $externalKey) {
            $changes = ['draft' => $draft, 'author' => $actor, 'approved_by' => null];
            if (($row['status'] ?? '') === 'withdrawn') {
                $changes['status'] = 'draft';
            }
            if (!$id) {
                $changes['external_key'] = $externalKey ?: bin2hex(random_bytes(16));
                $changes['status'] = 'draft';
            }
            return $changes;
        });
    }

    public function pauseMany(array $versions, string $actor): int
    {
        if (!$versions || count($versions) > 25) {
            throw new LocalizedException(__('Choose up to 25 published campaigns on this page.'));
        }
        foreach ($versions as $id => $version) {
            if (!is_int($id) || $id < 1 || (!is_string($version) && !is_int($version))
                || !ctype_digit((string)$version) || (int)$version < 1
            ) {
                throw new LocalizedException(__('Review the selected campaign versions again.'));
            }
        }
        ksort($versions, SORT_NUMERIC);
        $db = $this->resource->getConnection();
        $db->beginTransaction();
        try {
            $stores = [];
            foreach ($versions as $id => $version) {
                $row = $this->records->get($id, true);
                array_push($stores, ...($row['live']['stores'] ?? []));
                if ($row['status'] !== 'active' || $row['version'] !== (int)$version) {
                    throw new LocalizedException(__('The selection changed. Reload and review it again. No campaigns were paused.'));
                }
            }
            foreach ($versions as $id => $version) {
                $this->action($id, (int)$version, 'pause', $actor);
            }
            $db->commit();
            $this->tags->invalidate($stores);
            return count($versions);
        } catch (\Throwable $error) {
            $db->rollBack();
            throw $error;
        }
    }

    public function withdrawImport(int $id, int $version, string $actor): void
    {
        $this->write($id, $version, $actor, 'undo_import', function (array $row) use ($actor): array {
            if ($row['status'] !== 'draft' || $row['live'] !== null || $row['author'] !== $actor) {
                throw new LocalizedException(__('Only unchanged, unpublished import drafts can be withdrawn.'));
            }
            return ['status' => 'withdrawn', 'approved_by' => null];
        });
    }

    public function action(
        int $id,
        int $version,
        string $action,
        string $actor,
        int $revision = 0,
        string $token = ''
    ): array {
        return $this->applyAction($id, $version, $action, $actor, $revision, $token);
    }

    public function applyAction(
        int $id,
        int $version,
        string $action,
        string $actor,
        int $revision,
        string $token,
        ?callable $progress = null,
        ?callable $beforeApply = null
    ): array {
        if ($id <= 0 || !in_array($action, ['publish', 'pause', 'restore', 'approve'], true)) {
            throw new LocalizedException(__('Choose a valid campaign action.'));
        }
        if (in_array($action, ['publish', 'approve'], true)) {
            $current = $this->get($id);
            if ($current['version'] !== $version) {
                throw new LocalizedException(__('This campaign changed. Reload it and review the latest version.'));
            }
            if ($current['status'] === 'withdrawn') {
                throw new LocalizedException(__('Save this withdrawn campaign as a new draft before publishing.'));
            }
            $this->review->verifyWithProgress($current, $token, $progress);
        }
        return $this->write($id, $version, $actor, $action, function (array $row) use (
            $id, $version, $action, $actor, $revision, $beforeApply
        ) {
            if ($action === 'pause') {
                if ($row['status'] !== 'active') {
                    throw new LocalizedException(__('Only a published campaign can be paused.'));
                }
                $this->publication->replace($id, $version + 1, null);
                return ['status' => 'paused'];
            }
            if ($action === 'restore') {
                foreach ($this->history($id) as $item) {
                    if ($item['revision'] === $revision) {
                        $data = $this->validator->normalize($item['data']);
                        $this->records->checkScope($data);
                        return ['draft' => $data, 'author' => $actor, 'approved_by' => null];
                    }
                }
                throw new LocalizedException(__('Select an available revision to restore.'));
            }
            $this->records->checkScope($row['draft']);
            // Claim the action inside the same short transaction as the revision and live pointer.
            if ($beforeApply) {
                $beforeApply($row);
            }
            if ($action === 'approve') {
                if ($actor === $row['author']) {
                    throw new LocalizedException(__('A different operator must approve this draft.'));
                }
                return ['approved_by' => $actor];
            }
            if ($this->config->approval() && (!$row['approved'] || $row['approved_by'] === $row['author'])) {
                throw new LocalizedException(__('Ask another operator to approve this revision first.'));
            }
            $draft = $this->validator->normalize($row['draft']);
            if ($draft['end'] && $draft['end'] <= time()) {
                throw new LocalizedException(__('This campaign has ended. Update the schedule before publishing.'));
            }
            $this->publication->replace($id, $version + 1, $draft);
            return ['live' => $draft, 'live_revision' => $version + 1, 'status' => 'active'];
        });
    }

    private function write(int $id, int $version, string $actor, string $action, callable $edit): array
    {
        if (trim($actor) === '' || mb_strlen($actor) > 128) {
            throw new LocalizedException(__('A valid operator is required.'));
        }
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName('kramkit_label_campaign');
        $db->beginTransaction();
        try {
            $row = $id ? $this->records->get($id, true) : [];
            if ($version !== ($row['version'] ?? 0)) {
                throw new LocalizedException(__('This campaign changed. Reload it and review the latest version.'));
            }
            $changes = $edit($row);
            $changes['version'] = ++$version;
            $changes['updated_at'] = gmdate('Y-m-d H:i:s');
            // Undo restores the editable draft even when the operator paused a different live revision.
            $snapshot = $changes['draft'] ?? $row['draft'];
            foreach (['draft', 'live'] as $field) {
                if (isset($changes[$field])) {
                    $changes[$field] = json_encode($changes[$field], JSON_THROW_ON_ERROR);
                }
            }
            if (!$id) {
                $db->insert($table, $changes);
                $id = (int)$db->lastInsertId($table);
            } else {
                $db->update($table, $changes, ['id = ?' => $id]);
            }
            $db->insert($this->resource->getTableName('kramkit_label_revision'), [
                'campaign_id' => $id, 'revision' => $version, 'action' => $action,
                'author' => $actor, 'data' => json_encode($snapshot, JSON_THROW_ON_ERROR),
                'created_at' => $changes['updated_at']
            ]);
            $db->delete($this->resource->getTableName('kramkit_label_review'), ['campaign_id = ?' => $id]);
            $db->update($this->resource->getTableName('kramkit_label_finalization'), [
                'status' => 'stale', 'tickets' => null, 'updated_at' => $changes['updated_at'],
            ], ['campaign_id = ?' => $id, 'status IN (?)' => ['queued', 'running']]);
            $result = $this->get($id);
            $stores = in_array($action, ['publish', 'pause'], true)
                ? array_merge($row['live']['stores'] ?? [], $result['live']['stores'] ?? []) : [];
            if ($stores) {
                $this->tags->schedule($stores);
            }
            $db->commit();
            if ($stores) {
                $this->tags->invalidate($stores);
            }
            return $result;
        } catch (\Throwable $error) {
            $db->rollBack();
            throw $error;
        }
    }
}
