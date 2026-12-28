<?php
declare(strict_types=1);

namespace KramKit\ProductLabels\Plugin;

use KramKit\ProductLabels\Model\Storage\CatalogChanges;
use Magento\Catalog\Model\ResourceModel\Product\Action;

/** The bulk resource writes EAV values directly, without individual product save events. */
class BulkAttributes
{
    public function __construct(private readonly CatalogChanges $changes)
    {
    }

    public function aroundUpdateAttributes(Action $subject, callable $proceed, $entityIds, $attrData, $storeId)
    {
        if (!$entityIds || !$attrData) {
            return $proceed($entityIds, $attrData, $storeId);
        }
        // Keep the final check and the bulk write in the same catalog transaction.
        $db = $subject->getConnection();
        $db->beginTransaction();
        try {
            $result = $proceed($entityIds, $attrData, $storeId);
            $this->changes->invalidateRunning();
            $db->commit();
            return $result;
        } catch (\Throwable $error) {
            $db->rollBack();
            throw $error;
        }
    }
}
