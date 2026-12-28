<?php

declare(strict_types=1);

namespace KramKit\ProductLabels\Model\Storage;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;

class Records
{
    public function __construct(private readonly ResourceConnection $resource, private readonly Access $access)
    {
    }

    public function get(int $id, bool $lock = false): array
    {
        $db = $this->resource->getConnection();
        $row = $db->fetchRow($db->select()->from($this->resource->getTableName('kramkit_label_campaign'))
            ->where('id = ?', $id)->forUpdate($lock));
        if (!$row || !($record = $this->read($row))) {
            throw new NoSuchEntityException(__('This campaign is unavailable.'));
        }
        return $record;
    }

    public function read(array $row): ?array
    {
        foreach (['draft', 'live'] as $key) {
            if ($row[$key] !== null) {
                $row[$key] = json_decode($row[$key], true, 64, JSON_THROW_ON_ERROR);
                if (!$this->access->allows($row[$key]['stores'])) {
                    return null;
                }
            }
        }
        foreach (['version', 'id', 'live_revision'] as $key) {
            $row[$key] = (int)$row[$key];
        }
        $row['approved'] = !empty($row['approved_by']);
        return $row;
    }

    public function checkScope(array $data): void
    {
        $this->access->check($data['stores']);
        $db = $this->resource->getConnection();
        foreach ([
            ['stores','store','store_id'], ['groups','customer_group','customer_group_id'],
            ['categories','catalog_category_entity','entity_id']
        ] as [$field, $table, $column]) {
            if (!$data[$field]) {
                continue;
            }
            $found = $db->fetchCol($db->select()->from($this->resource->getTableName($table), $column)
                ->where($column . ' IN (?)', $data[$field]));
            if (array_diff($data[$field], $found)) {
                throw new LocalizedException(__('Check unavailable values in %1.', $field));
            }
        }
        $skus = array_unique(array_merge($data['skus'], $data['exclude']));
        foreach (array_chunk($skus, 500) as $chunk) {
            $found = $db->fetchCol($db->select()->from($this->resource->getTableName('catalog_product_entity'), 'sku')
                ->where('sku IN (?)', $chunk));
            if ($missing = array_diff($chunk, $found)) {
                throw new LocalizedException(__('Unknown SKU "%1". Check the spelling and case.', reset($missing)));
            }
        }
    }
}
