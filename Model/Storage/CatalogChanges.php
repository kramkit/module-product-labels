<?php
declare(strict_types=1);

namespace KramKit\ProductLabels\Model\Storage;

use Magento\Framework\App\ResourceConnection;

class CatalogChanges
{
    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    public function invalidateRunning(): void
    {
        $this->resource->getConnection()->update(
            $this->resource->getTableName('kramkit_label_finalization'),
            ['status' => 'stale', 'tickets' => null, 'updated_at' => gmdate('Y-m-d H:i:s')],
            ['status = ?' => 'running']
        );
    }
}
