<?php
declare(strict_types=1);

namespace KramKit\ProductLabels\Model\Decision;

use Magento\Catalog\Model\Product;
use Magento\Eav\Model\Config;

class AttributeCatalog
{
    private const INPUTS = ['text', 'textarea', 'boolean', 'select', 'multiselect', 'date'];
    private const PROTECTED = ['price', 'special_price', 'tier_price', 'cost', 'msrp', 'quantity_and_stock_status'];

    public function __construct(private readonly Config $eav)
    {
    }

    public function available(array $codes): array
    {
        $attributes = [];
        foreach ($codes as $code) {
            $attribute = $this->eav->getAttribute(Product::ENTITY, $code);
            if ($attribute->getAttributeId() && $attribute->getIsVisibleOnFront()
                && in_array($attribute->getFrontendInput(), self::INPUTS, true)
                && !in_array($code, self::PROTECTED, true)
            ) {
                $attributes[$code] = $attribute;
            }
        }
        return $attributes;
    }
}
