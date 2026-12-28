<?php
declare(strict_types=1);

namespace KramKit\ProductLabels\Test\Unit;

use KramKit\ProductLabels\Model\Decision\Prices;
use Magento\Catalog\Helper\Data as Catalog;
use Magento\Catalog\Model\Product;
use Magento\CatalogRule\Model\ResourceModel\Rule;
use Magento\Customer\Api\GroupRepositoryInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Pricing\PriceCurrencyInterface;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Store\Model\Store;
use Magento\Tax\Model\Config as TaxConfig;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class PricesTest extends TestCase
{
    public function testSavingsUseDisplayedMinorUnitsAndRoundPercentageDown(): void
    {
        $catalog = $this->createStub(Catalog::class);
        $catalog->method('getTaxPrice')->willReturnCallback(static fn ($item, float $price): float => $price);
        $prices = $this->prices($catalog);

        $almost = $this->display($prices, 100.00, 80.01, TaxConfig::DISPLAY_TYPE_EXCLUDING_TAX);
        self::assertSame(['regular_minor' => 10000, 'final_minor' => 8001, 'amount_minor' => 1999, 'percent' => 19], $almost);
        $full = $this->display($prices, 100.00, 80.00, TaxConfig::DISPLAY_TYPE_EXCLUDING_TAX);
        self::assertSame(20, $full['percent']);
        self::assertSame(0, $this->display($prices, 100.00, 99.996, TaxConfig::DISPLAY_TYPE_EXCLUDING_TAX)['percent']);
    }

    public function testDualTaxDisplayCanVerifyPercentageWithoutPublishingDifferentAmounts(): void
    {
        $catalog = $this->createStub(Catalog::class);
        $catalog->method('getTaxPrice')->willReturnCallback(
            static fn ($item, float $price, bool $including): float => $including ? $price * 1.20 : $price
        );
        $display = $this->display($this->prices($catalog), 100, 80, TaxConfig::DISPLAY_TYPE_BOTH);
        self::assertSame(20, $display['percent']);
        self::assertNull($display['amount_minor']);
        self::assertNull($display['final_minor']);
        self::assertNull($display['regular_minor']);
    }

    private function prices(Catalog $catalog): Prices
    {
        return new Prices(
            $this->createStub(ResourceConnection::class),
            $this->createStub(Rule::class),
            $this->createStub(TimezoneInterface::class),
            $this->createStub(TaxConfig::class),
            $this->createStub(ScopeConfigInterface::class),
            $catalog,
            $this->createStub(GroupRepositoryInterface::class),
            $this->createStub(PriceCurrencyInterface::class),
            new NullLogger()
        );
    }

    private function display(Prices $prices, float $regular, float $final, int $tax): array
    {
        return (new \ReflectionMethod($prices, 'display'))->invoke(
            $prices,
            $this->createStub(Product::class),
            $regular,
            $final,
            $tax,
            0,
            $this->createStub(Store::class)
        );
    }
}
