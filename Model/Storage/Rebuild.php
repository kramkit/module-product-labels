<?php
declare(strict_types=1);

namespace KramKit\ProductLabels\Model\Storage;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Lock\LockManagerInterface;

class Rebuild
{
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Publication $publication,
        private readonly PageTags $tags,
        private readonly LockManagerInterface $lock
    ) {
    }

    public function execute(): int
    {
        $key = 'kramkit_label_rebuild';
        if (!$this->lock->lock($key, 0)) {
            throw new LocalizedException(__('A publication rebuild is already running.'));
        }
        $db = $this->resource->getConnection();
        try {
            $db->beginTransaction();
            $rows = $db->fetchAll($db->select()->from($this->resource->getTableName('kramkit_label_campaign'),
                ['id', 'live_revision', 'live', 'status'])->order('id')->forUpdate());
            $table = $this->resource->getTableName('kramkit_label_publication');
            $stores = $db->fetchCol($db->select()->distinct()->from($table, ['store_id']));
            $db->delete($table);
            $db->delete($this->resource->getTableName('kramkit_label_candidate'));
            $count = 0;
            foreach ($rows as $row) {
                if ($row['status'] === 'active') {
                    $data = json_decode($row['live'], true, 64, JSON_THROW_ON_ERROR);
                    $this->publication->replace((int)$row['id'], (int)$row['live_revision'], $data);
                    array_push($stores, ...$data['stores']);
                    ++$count;
                }
            }
            $this->tags->schedule($stores);
            $db->commit();
            $this->tags->invalidate($stores);
            return $count;
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        } finally {
            $this->lock->unlock($key);
        }
    }
}
