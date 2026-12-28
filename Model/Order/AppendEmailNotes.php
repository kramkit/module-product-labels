<?php

declare(strict_types=1);

namespace KramKit\ProductLabels\Model\Order;

use KramKit\ProductLabels\Block\Order\FrozenNotes;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Block\Order\Email\Items;
use Psr\Log\LoggerInterface;
use Throwable;

class AppendEmailNotes
{
    public function __construct(private readonly LoggerInterface $logger)
    {
    }

    public function afterToHtml(Items $subject, string $html): string
    {
        try {
            $notes = $subject->getChildBlock('kramkit_order_email_notes');
            if ($html === '' || !$notes instanceof FrozenNotes) {
                return $html;
            }
            $order = $subject->getOrder();
            if ($order instanceof OrderInterface) {
                $notes->setData('purchase_order', (int)$order->getEntityId())
                    ->setData('purchase_store', (int)$order->getStoreId());
                return $html . $notes->toHtml();
            }
        } catch (Throwable) {
            $this->logger->warning('Product Labels could not render optional order email notes.');
        }
        return $html;
    }
}
