<?php
declare(strict_types=1);

namespace KramKit\ProductLabels\Test\Unit;

use KramKit\ProductLabels\Model\Decision\Inventory;
use Magento\InventorySalesApi\Model\GetSalableQtyInterface;
use PHPUnit\Framework\TestCase;

class InventoryTest extends TestCase
{
    public function testOneUnitFailureWithPositiveFractionalStockIsInconclusive(): void
    {
        $this->assertNull($this->depleted(0.5));
        $this->assertFalse($this->depleted(0.0));
        $this->assertFalse($this->depleted(-1.0));
    }

    private function depleted(float $quantity): ?bool
    {
        $type = new \ReflectionClass(Inventory::class);
        $inventory = $type->newInstanceWithoutConstructor();
        $source = $this->createStub(GetSalableQtyInterface::class);
        $source->method('execute')->willReturn($quantity);
        $type->getProperty('quantity')->setValue($inventory, $source);
        return $type->getMethod('depleted')->invoke($inventory, 'FRACTIONAL', 1);
    }
}
