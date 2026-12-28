<?php
declare(strict_types=1);

namespace KramKit\ProductLabels\Observer;

use KramKit\ProductLabels\Model\Storage\CatalogChanges;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;

/** A catalog edit can affect an already checked batch, including a competing campaign. */
class InvalidateFinalChecks implements ObserverInterface
{
    public function __construct(private readonly CatalogChanges $changes)
    {
    }

    public function execute(Observer $observer): void
    {
        $this->changes->invalidateRunning();
    }
}
