<?php
declare(strict_types=1);

namespace KramKit\ProductLabels\Test\Unit;

use KramKit\ProductLabels\Model\VariantReview;
use PHPUnit\Framework\TestCase;

class VariantReviewTest extends TestCase
{
    public function testPrivatePricesAreNeverExposedEvenWhenAmountsExist(): void
    {
        $child = ['sku' => 'MIST-S', 'name' => 'Mist', 'price_visible' => false,
            'regular_minor' => 10000, 'final_minor' => 7500];
        $row = VariantReview::row($child, [['text' => 'Old']], [['text' => 'New']],
            ['status' => 'suppressed', 'reason' => 'family', 'winner' => 12], [12], 'EUR');
        self::assertNull($row['prices']);
        self::assertSame(['Old'], $row['before']);
        self::assertSame(['New'], $row['after']);
        self::assertSame('family', $row['reason']);
        self::assertSame(12, $row['winner']);
    }

    public function testMissFilterAndSearchApplyBeforePagination(): void
    {
        $rows = [];
        for ($i = 1; $i <= 45; ++$i) {
            $rows[] = ['sku' => 'PINE-' . $i, 'name' => 'Pine', 'status' => $i % 2 ? 'excluded' : 'shown'];
        }
        $page = VariantReview::page($rows, 'pine', 'misses', 20);
        self::assertSame(23, $page['total']);
        self::assertCount(3, $page['rows']);
        self::assertSame(['PINE-41', 'PINE-43', 'PINE-45'], array_column($page['rows'], 'sku'));
        self::assertSame(0, VariantReview::page($rows, 'mist', 'all', 0)['total']);
    }

    public function testOnlyCompleteVerifiedVisiblePricePairsAreReturned(): void
    {
        $child = ['sku' => 'PINE-M', 'price_visible' => true, 'regular_minor' => 1299, 'final_minor' => 999];
        $trace = ['status' => 'shown', 'reason' => 'matched'];
        self::assertSame(['regular' => 12.99, 'final' => 9.99, 'currency' => 'EUR'],
            VariantReview::row($child, [], [], $trace, [], 'EUR')['prices']);
        unset($child['final_minor']);
        self::assertNull(VariantReview::row($child, [], [], $trace, [], 'EUR')['prices']);
    }
}
