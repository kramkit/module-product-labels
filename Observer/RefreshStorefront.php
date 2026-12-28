<?php
declare(strict_types=1);

namespace KramKit\ProductLabels\Observer;

use KramKit\ProductLabels\Model\Storage\PageTags;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Store\Model\StoreManagerInterface;

class RefreshStorefront implements ObserverInterface
{
    public function __construct(private readonly StoreManagerInterface $stores, private readonly PageTags $tags)
    {
    }

    public function execute(Observer $observer): void
    {
        $event = $observer->getEvent();
        if (!array_intersect((array)$event->getChangedPaths(), [
            'kramkit_productlabels/general/enabled', 'kramkit_productlabels/general/static_rendering',
            'kramkit_productlabels/insights/enabled', 'kramkit_productlabels/insights/study'
        ])) {
            return;
        }

        if ($event->getStore()) {
            $stores = [(int)$this->stores->getStore($event->getStore())->getId()];
        } elseif ($event->getWebsite()) {
            $stores = $this->stores->getWebsite($event->getWebsite())->getStoreIds();
        } else {
            $stores = array_keys($this->stores->getStores());
        }
        $this->tags->schedule($stores);
        $this->tags->invalidate($stores);
    }
}
