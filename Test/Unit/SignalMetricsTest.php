<?php
declare(strict_types=1);

namespace KramKit\ProductLabels\Test\Unit;

use KramKit\ProductLabels\Model\Decision\AttributeCatalog;
use KramKit\ProductLabels\Model\Decision\Conditions;
use KramKit\ProductLabels\Model\Decision\SignalMetrics;
use KramKit\ProductLabels\Model\Engine;
use KramKit\ProductLabels\Model\Validator;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;

class SignalMetricsTest extends TestCase
{
    public function testNetSalesKeepDistinctOrderSamplesAndRespectWindowBoundaries(): void
    {
        $metrics = new SignalMetrics();
        $now = 31 * SignalMetrics::DAY;
        $orders = [
            1 => $now - 6 * SignalMetrics::DAY,
            2 => $now - 7 * SignalMetrics::DAY,
            3 => $now - 14 * SignalMetrics::DAY,
            4 => $now - 30 * SignalMetrics::DAY,
            5 => $now - 30 * SignalMetrics::DAY - 1,
            6 => $now,
        ];
        $items = [
            $this->line(1, 11, '2.5000', '2.0000', '0.5000', '0.2500'),
            $this->line(1, 11, '1.0000', '1.0000'),
            $this->line(2, 11, '1.0000', '1.0000'),
            $this->line(3, 11, '1.0000', '1.0000'),
            $this->line(4, 11, '1.0000', '1.0000'),
            $this->line(5, 11, '4.0000', '4.0000'),
            $this->line(6, 11, '6.0000', '6.0000'),
            $this->line(7, 11, '8.0000', '8.0000'),
            $this->line(2, 12, '1.0000', '1.0000', refunded: '1.0000'),
            $this->line(2, 13, '1.0000', '0.0000'),
        ];
        self::assertSame([
            11 => ['month' => 57500, 'month_orders' => 4, 'recent' => 37500, 'recent_orders' => 2, 'previous' => 10000],
        ], $metrics->sales($orders, $items, $now));
    }

    public function testCategoryRankingKeepsTiesAndRequiresTrendingBaseline(): void
    {
        $same = ['month' => 20, 'month_orders' => 5, 'recent' => 12, 'recent_orders' => 4, 'previous' => 8];
        $sales = [
            1 => $same,
            2 => ['month_orders' => 7, 'recent_orders' => 6] + $same,
            3 => ['month' => 25, 'recent' => 22, 'previous' => 0] + $same,
            4 => ['month' => 5, 'recent' => 2, 'previous' => 2] + $same,
        ];
        $memberships = [
            ['product_id' => 1, 'category_id' => 5],
            ['product_id' => 2, 'category_id' => 5],
            ['product_id' => 3, 'category_id' => 6],
            ['product_id' => 4, 'category_id' => 6],
        ];
        self::assertSame([
            1 => ['bestseller' => [5 => 5], 'trending' => [5 => 4]],
            2 => ['bestseller' => [5 => 7], 'trending' => [5 => 6]],
            3 => ['bestseller' => [6 => 5]],
        ], (new SignalMetrics())->categoryWinners($sales, $memberships));
    }

    public function testRatingsCountEachApprovedReviewOnceAcrossDimensions(): void
    {
        $votes = [
            ['review_id' => 1, 'rating_id' => 1, 'percent' => 100],
            ['review_id' => 1, 'rating_id' => 2, 'percent' => 60],
            ['review_id' => 2, 'rating_id' => 1, 'percent' => 80],
            ['review_id' => 2, 'rating_id' => 1, 'percent' => 80],
            ['review_id' => 3, 'rating_id' => 1, 'percent' => 79],
            ['review_id' => 999, 'rating_id' => 1, 'percent' => 100],
        ];
        self::assertSame([10 => ['top_rated' => 2]], (new SignalMetrics())->ratings([1 => 10, 2 => 10, 3 => 11], $votes));
    }

    public function testEngineUsesFreshStoreEvidenceAndDoesNotReturnObservations(): void
    {
        $conditions = new Conditions();
        $validator = new Validator($conditions, $this->createStub(AttributeCatalog::class));
        $engine = new Engine($conditions);
        $context = ['store' => 1, 'group' => 0, 'time' => 1000, 'surface' => 'product'];
        $fact = [
            'visible' => true, 'can_buy' => true, 'price_visible' => true, 'type' => 'simple',
            'sku' => 'PACK', 'name' => 'Weekend pack', 'conditions' => [], 'categories' => [2],
            'signals' => ['sales_ready' => true, 'ratings_ready' => true, 'signal_until' => 2000,
                'bestseller' => [2 => 6], 'trending' => [2 => 4], 'top_rated' => 7],
        ];
        foreach (SignalMetrics::RECIPES as $recipe) {
            $recipeCampaign = ['id' => 1] + $validator->normalize([
                'recipe' => $recipe, 'name' => 'Signal fixture', 'text' => 'Shopper message',
                'stores' => [1], 'categories' => [2], 'threshold' => 4,
            ]);
            $result = $engine->evaluate([$recipeCampaign], $fact, $context);
            self::assertSame('parent', $recipeCampaign['variant']);
            self::assertSame('matched', $result['trace'][1]['reason']);
            self::assertSame(2000, $result['labels'][0]['end']);
            self::assertArrayNotHasKey('signals', $result['labels'][0]);

            $stale = array_replace($context, ['time' => 2000]);
            self::assertSame('signal_unavailable', $engine->evaluate([$recipeCampaign], $fact, $stale)['trace'][1]['reason']);
            $tooFew = array_replace($recipeCampaign, ['threshold' => 8]);
            self::assertSame('signal_sample', $engine->evaluate([$tooFew], $fact, $context)['trace'][1]['reason']);
        }
    }

    public function testCategorySignalRejectsAnAmbiguousPopulation(): void
    {
        $validator = new Validator(new Conditions(), $this->createStub(AttributeCatalog::class));
        $this->expectException(LocalizedException::class);
        $validator->normalize([
            'recipe' => 'trending', 'name' => 'Several categories', 'text' => 'Trending',
            'stores' => [1], 'categories' => [2, 3], 'threshold' => 5,
        ]);
    }

    public function testSelectableWindowsUseNetUnitsAndAdjacentPeriods(): void
    {
        $metrics = new SignalMetrics();
        $now = 100 * SignalMetrics::DAY;
        $orders = [1 => $now - 6 * SignalMetrics::DAY, 2 => $now - 8 * SignalMetrics::DAY,
            3 => $now - 29 * SignalMetrics::DAY, 4 => $now - 59 * SignalMetrics::DAY];
        $items = [
            $this->line(1, 11, '4.0000', '4.0000', refunded: '1.0000'),
            $this->line(1, 11, '1.0000', '1.0000'),
            $this->line(2, 11, '2.0000', '2.0000'),
            $this->line(3, 11, '1.0000', '1.0000', canceled: '1.0000'),
            $this->line(4, 11, '1.0000', '1.0000'),
        ];
        $sales = $metrics->salesWindows($orders, $items, $now);
        self::assertSame(['recent' => 40000, 'orders' => 1, 'previous' => 20000], $sales[11][7]);
        $winners = $metrics->categoryWindowWinners($sales, [['product_id' => 11, 'category_id' => 2]]);
        self::assertSame(['orders' => 1, 'units' => 40000], $winners[11]['signal_windows']['trending'][7][2]);
        self::assertSame(['orders' => 2, 'units' => 60000], $winners[11]['signal_windows']['bestseller'][30][2]);
        self::assertSame(['orders' => 2, 'units' => 60000], $winners[11]['signal_windows']['trending'][30][2]);
    }

    public function testDynamicSignalCopyAndStoreLocalEndFailClosed(): void
    {
        $conditions = new Conditions();
        $validator = new Validator($conditions, $this->createStub(AttributeCatalog::class));
        $engine = new Engine($conditions);
        $campaign = ['id' => 1] + $validator->normalize([
            'recipe' => 'bestseller', 'name' => 'Fixture', 'text' => '{sales_count} in {period_days} days until {end_date}',
            'stores' => [1], 'categories' => [2], 'threshold' => 1, 'signal_window' => '14',
            'end' => 1735691400,
        ]);
        $context = ['store' => 1, 'group' => 0, 'time' => 1000, 'surface' => 'product'];
        $fact = ['visible' => true, 'can_buy' => true, 'price_visible' => true, 'type' => 'simple',
            'sku' => 'PACK', 'name' => 'Pack', 'conditions' => [], 'categories' => [2],
            'store_timezone' => 'Europe/Kyiv', 'signals' => ['sales_ready' => true, 'signal_until' => 2000,
                'signal_windows' => ['bestseller' => [14 => [2 => ['orders' => 2, 'units' => 12500]]]]]];
        self::assertSame('1.25 in 14 days until 2025-01-01', $engine->evaluate([$campaign], $fact, $context)['labels'][0]['text']);
        unset($fact['store_timezone']);
        self::assertSame('variable_unknown', $engine->evaluate([$campaign], $fact, $context)['trace'][1]['reason']);
        $fact['store_timezone'] = 'Europe/Kyiv';
        unset($fact['signals']['signal_windows']['bestseller'][14][2]['units']);
        self::assertSame('variable_unknown', $engine->evaluate([$campaign], $fact, $context)['trace'][1]['reason']);
        $fact['signals']['signal_windows'] = [];
        self::assertSame('signal_not_qualified', $engine->evaluate([$campaign], $fact, $context)['trace'][1]['reason']);
    }

    private function line(
        int $order,
        int $product,
        string $ordered,
        string $invoiced,
        string $canceled = '0.0000',
        string $refunded = '0.0000'
    ): array {
        return [
            'order_id' => $order, 'product_id' => $product,
            'qty_ordered' => $ordered, 'qty_invoiced' => $invoiced,
            'qty_canceled' => $canceled, 'qty_refunded' => $refunded,
        ];
    }
}
