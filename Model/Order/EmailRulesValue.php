<?php

declare(strict_types=1);

namespace KramKit\ProductLabels\Model\Order;

use Magento\Framework\App\Config\Value;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\ScopeInterface;

class EmailRulesValue extends Value
{
    public function beforeSave(): static
    {
        $value = $this->getValue();
        if (is_string($value) && trim($value) === '') {
            return parent::beforeSave();
        }
        if (!is_string($value) || $this->getScope() !== ScopeInterface::SCOPE_STORES
            || EmailRules::parse($value, (int)$this->getScopeId()) === null
        ) {
            throw new LocalizedException(__(
                'Enter valid informational email notes for this store view with exact SKUs and distinct audiences.'
            ));
        }
        return parent::beforeSave();
    }
}
