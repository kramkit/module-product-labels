<?php
declare(strict_types=1);

namespace KramKit\ProductLabels\Test\Unit;

use KramKit\ProductLabels\Model\Decision\AttributeCatalog;
use KramKit\ProductLabels\Model\Decision\Conditions;
use KramKit\ProductLabels\Model\Engine;
use KramKit\ProductLabels\Model\Validator;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;

class EngineTest extends TestCase
{
    private Engine $engine;
    private Validator $validator;
    private Conditions $conditions;
    private array $context;

    protected function setUp(): void
    {
        $this->conditions = new Conditions();
        $attributes = $this->createStub(AttributeCatalog::class);
        $attributes->method('available')->willReturn(['color' => true]);
        $this->validator = new Validator($this->conditions, $attributes);
        $this->engine = new Engine($this->conditions);
        $this->context = ['store' => 1, 'group' => 0, 'time' => 100000, 'surface' => 'product'];
    }

    public function testSurfaceDesignHonorsLimitsAndKeepsOtherSurfacesIndependent(): void
    {
        $campaign = $this->campaign(1, ['scale' => 125, 'overrides' => ['product' => ['position' => 'name', 'radius' => 10]]]);
        $label = $this->evaluate($campaign, $this->product())['labels'][0];
        self::assertSame(['name', 10, 125], [$label['position'], $label['radius'], $label['scale']]);
        $this->context['surface'] = 'list';
        self::assertSame(-1, $this->evaluate($campaign, $this->product())['labels'][0]['radius']);
        $this->expectException(LocalizedException::class);
        $this->campaign(2, ['overrides' => ['product' => ['radius' => 3200]]]);
    }

    public function testSelectedOfferUsesItsOwnEvidence(): void
    {
        $campaign = $this->campaign(1, [
            'recipe' => 'sale', 'text' => '{percent}% off', 'minimum' => 20, 'skus' => ['PACK'],
        ]);
        $pine = $this->product('PINE', ['percent' => 25, 'formatted_amount' => '$30.00', 'amount_minor' => 3000]);
        $mist = $this->product('MIST', ['price_visible' => false]);
        $parent = $this->product('PACK', ['type' => 'configurable', 'variants' => [2 => $pine, 3 => $mist]]);
        self::assertSame([], $this->evaluate($campaign, $parent)['labels']);
        $selected = $this->evaluate($campaign, $parent + ['selected_id' => 2]);
        self::assertSame('25% off', $selected['labels'][0]['text']);
        self::assertSame('price_hidden', $this->evaluate($campaign, $parent + ['selected_id' => 3])['trace'][1]['reason']);
        self::assertSame('invalid_selection', $this->evaluate($campaign, $parent + ['invalid_selection' => true])['trace'][1]['reason']);
    }

    public function testWinnerReasonsPriorityPlacementAndDensity(): void
    {
        $campaigns = [
            $this->campaign(9, ['text' => 'Extra', 'position' => 'above', 'family' => 'tag', 'priority' => 25]),
            $this->campaign(7, ['text' => 'Category', 'position' => 'name', 'family' => 'collection', 'priority' => 19]),
            $this->campaign(8, ['text' => 'Other', 'position' => 'price', 'family' => 'extra', 'priority' => 19]),
            $this->campaign(5, ['text' => 'Offer', 'priority' => 15]),
            $this->campaign(6, ['text' => 'Declined', 'position' => 'top-start', 'family' => 'other', 'priority' => 18]),
            $this->campaign(3, ['text' => 'Declined', 'priority' => 15]),
        ];
        $evaluation = $this->engine->evaluate($campaigns, $this->product(), $this->context);
        self::assertSame(['Declined', 'Category'], array_column($evaluation['labels'], 'text'));
        self::assertSame(['status' => 'suppressed', 'reason' => 'family', 'winner' => 3], $evaluation['trace'][5]);
        self::assertSame('duplicate', $evaluation['trace'][6]['reason']);
        self::assertSame('placement', $evaluation['trace'][8]['reason']);
        self::assertSame('surface_limit', $evaluation['trace'][9]['reason']);

        $duplicate = $this->campaign(1, ['text' => 'declined', 'position' => 'name', 'family' => 'label', 'priority' => 20]);
        $evaluation = $this->engine->evaluate([$campaigns[5], $duplicate], $this->product(), $this->context);
        self::assertSame(['status' => 'suppressed', 'reason' => 'duplicate', 'winner' => 3], $evaluation['trace'][1]);
    }

    public function testTwelveRecipesUseTheirEvidenceAndPublicCopy(): void
    {
        $recipes = [
            'sale' => ['text' => '{percent}% off', 'minimum' => 20],
            'amount' => ['text' => '{amount} saved', 'minimum' => 15],
            'new' => ['text' => 'New'],
            'manual' => ['text' => 'Choice'],
            'low_stock' => ['text' => 'Low stock', 'threshold' => 3],
            'sold_out' => ['text' => 'Sold out'],
            'back_in_stock' => ['text' => 'Back in stock', 'threshold' => 1],
            'attribute' => ['text' => 'Pine', 'conditions' => ['field' => 'attribute:color', 'op' => 'eq', 'value' => 2]],
            'ending' => ['text' => 'Ending', 'threshold' => 2],
            'collection' => ['text' => 'Collection'],
            'spotlight' => ['text' => 'Spotlight'],
            'exclusive' => ['text' => 'Exclusive', 'confirmed' => true],
        ];
        foreach ($recipes as $recipe => $input) {
            $campaign = $this->campaign(1, $input + [
                'recipe' => $recipe, 'skus' => [], 'categories' => [7], 'all_products' => false,
            ]);
            $fact = $this->product('PACK', [
                'percent' => 25, 'formatted_amount' => '$30.00', 'amount_minor' => 3000,
                'new_from' => 99000, 'new_to' => 105000, 'salable' => $recipe !== 'sold_out', 'stock_qty' => 2.5,
                'restocked_at' => 99000, 'offer_end' => 103600, 'conditions' => ['attribute:color' => 2],
            ]);
            $evaluation = $this->evaluate($campaign, $fact);
            self::assertSame('shown', $evaluation['trace'][1]['status'], $recipe);
            self::assertSame([
                'text', 'short_text', 'detail', 'url', 'image', 'scale', 'border', 'radius', 'inset', 'style', 'color', 'foreground', 'position', 'family', 'end',
            ], array_keys($evaluation['labels'][0]));
        }
    }

    public function testUnknownFactsStayUnknownThroughNegationAndQuoteOffersAreExcluded(): void
    {
        $node = ['none' => [['field' => 'stock_qty', 'op' => 'lt', 'value' => 3]]];
        self::assertNull($this->conditions->matches($node, []));
        self::assertNull($this->conditions->matches($node, ['stock_qty' => null]));
        self::assertTrue($this->conditions->matches($node, ['stock_qty' => 5.0]));
        self::assertNull($this->conditions->matches(
            ['field' => 'attribute:color', 'op' => 'neq', 'value' => 'red'],
            ['attribute:color' => 2]
        ));
        $rule = $this->campaign(1, ['conditions' => $node, 'surfaces' => ['cart']]);
        $this->context['surface'] = 'cart';
        self::assertSame('quote_context_required', $this->evaluate($rule, $this->product())['trace'][1]['reason']);
    }

    public function testScopeIntervalsAndTranslation(): void
    {
        $campaign = $this->campaign(1, [
            'text' => 'New colors', 'start' => 100000, 'end' => 101000, 'groups' => [0], 'stores' => [1, 2],
            'translations' => [2 => ['text' => 'Couleurs d’été']],
        ]);
        self::assertSame('New colors', $this->evaluate($campaign, $this->product())['labels'][0]['text']);
        $this->context['store'] = 2;
        self::assertSame('Couleurs d’été', $this->evaluate($campaign, $this->product())['labels'][0]['text']);
        $this->context['time'] = 101000;
        self::assertSame('ended', $this->evaluate($campaign, $this->product())['trace'][1]['reason']);
        $this->context['group'] = 2;
        self::assertSame('audience', $this->evaluate($campaign, $this->product())['trace'][1]['reason']);
    }

    public function testUnsafeCampaignsAreRejected(): void
    {
        $checks = [
            ['url' => '//example.test'],
            ['url' => '/%5Cexample.test'],
            ['url' => 'https://shop.example.test\\@example.test'],
            ['text' => '<b>Offer</b>'],
            ['text' => 'Only {qty} left'],
            ['image' => '../label.svg'],
            ['stores' => ['1']],
            ['conditions' => ['field' => 'attribute:private_cost', 'op' => 'exists']],
            ['conditions' => ['none' => []]],
            ['css' => 'position:fixed'],
            ['recipe' => 'exclusive', 'confirmed' => false],
        ];
        foreach ($checks as $data) {
            try {
                $this->campaign(1, $data);
                self::fail('Accepted unsafe campaign data: ' . json_encode($data, JSON_THROW_ON_ERROR));
            } catch (LocalizedException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }
        $valid = $this->campaign(1, ['url' => '/en/collection', 'image' => 'kramkit/productlabels/' . str_repeat('a', 32) . '.webp']);
        self::assertSame('/en/collection', $valid['url']);
    }

    public function testCompiledTargetsMatchTheCompleteTraceIncludingExcludedDrafts(): void
    {
        $rules = [];
        foreach (range(1, 25) as $id) {
            $rules[] = $this->campaign($id, [
                'priority' => 30 - $id, 'all_products' => $id % 8 === 0, 'categories' => [$id],
                'skus' => ['Item-' . $id], 'family' => 'group' . ($id % 3),
                'position' => $id % 2 ? 'name' : 'price', 'text' => 'Message ' . $id,
                'exclude' => ['Item-9'], 'variant' => $id % 5 ? 'auto' : 'selected'
            ]);
        }
        $plan = $this->engine->prepare($rules);
        foreach ([
            $this->product('Item-5'), $this->product('Item-9'), $this->product('Item-24', ['categories' => [23, 25]]),
            $this->product('Parent', ['type' => 'configurable', 'selected_id' => 8, 'variants' => [8 => $this->product('Item-25')]]),
            ['visible' => false]
        ] as $product) {
            $full = $this->engine->evaluate($rules, $product, $this->context);
            self::assertSame($full['labels'], $this->engine->decide($plan, $product, $this->context, false)['labels']);
            foreach ([1, 7, 21, 24, 25] as $focus) {
                $result = $this->engine->decide($plan, $product, $this->context, true, $focus);
                self::assertSame($full['labels'], $result['labels']);
                self::assertSame([$focus => $full['trace'][$focus]], $result['trace']);
            }
        }
    }

    private function evaluate(array $campaign, array $product): array
    {
        return $this->engine->evaluate([$campaign], $product, $this->context);
    }

    private function campaign(int $id, array $data): array
    {
        return ['id' => $id] + $this->validator->normalize($data + [
            'name' => 'Seasonal gear', 'text' => 'Recommended', 'stores' => [1], 'all_products' => true,
        ]);
    }

    private function product(string $sku = 'PACK', array $data = []): array
    {
        return $data + [
            'sku' => $sku, 'name' => 'Weekend pack', 'type' => 'simple', 'categories' => [7], 'conditions' => [],
            'visible' => true, 'price_visible' => true, 'can_buy' => true, 'purchasable' => true,
        ];
    }
}
