<?php

declare(strict_types=1);

namespace KramKit\ProductLabels\Observer;

use KramKit\ProductLabels\Model\Order\EmailSnapshot;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Quote\Model\Quote;
use Magento\Sales\Model\Order;
use Psr\Log\LoggerInterface;
use Throwable;

class PrepareOrderEmailNotes implements ObserverInterface
{
    public function __construct(
        private readonly EmailSnapshot $snapshot,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute(Observer $observer): void
    {
        try {
            $order = $observer->getEvent()->getOrder();
            $quote = $observer->getEvent()->getQuote();
            if ($order instanceof Order && $quote instanceof Quote) {
                $this->snapshot->prepare($order, $quote, time());
            }
        } catch (Throwable) {
            $this->logger->warning('Product Labels could not prepare optional order email notes.');
        }
    }
}
