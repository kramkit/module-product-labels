<?php

declare(strict_types=1);

namespace KramKit\ProductLabels\Observer;

use KramKit\ProductLabels\Model\Order\EmailNotes;
use KramKit\ProductLabels\Model\Order\EmailSnapshot;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Sales\Model\Order;
use Psr\Log\LoggerInterface;
use Throwable;

class CommitOrderEmailNotes implements ObserverInterface
{
    public function __construct(
        private readonly EmailSnapshot $snapshot,
        private readonly EmailNotes $notes,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute(Observer $observer): void
    {
        try {
            $order = $observer->getEvent()->getOrder();
            if (!$order instanceof Order) {
                return;
            }
            $record = $this->snapshot->take($order);
            if ($record && (int)$order->getEntityId() > 0 && (int)$order->getStoreId() === $record['store']) {
                $this->notes->insert((int)$order->getEntityId(), $record['store'], $record['notes']);
            }
        } catch (Throwable) {
            $this->logger->warning('Product Labels could not save optional order email notes.');
        }
    }
}
