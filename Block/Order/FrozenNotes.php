<?php

declare(strict_types=1);

namespace KramKit\ProductLabels\Block\Order;

use KramKit\ProductLabels\Model\Order\EmailNotes;
use Magento\Framework\View\Element\Template;

class FrozenNotes extends Template
{
    public function __construct(
        Template\Context $context,
        private readonly EmailNotes $notes,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function getNotes(): array
    {
        return $this->notes->read((int)$this->getData('purchase_order'), (int)$this->getData('purchase_store'));
    }
}
