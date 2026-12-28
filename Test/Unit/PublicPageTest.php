<?php
declare(strict_types=1);

namespace KramKit\ProductLabels\Test\Unit;

use KramKit\ProductLabels\Block\Storefront\Loader;
use KramKit\ProductLabels\Model\Engine;
use KramKit\ProductLabels\Model\Storage\Publication;
use KramKit\ProductLabels\Model\Storage\StaticFacts;
use KramKit\ProductLabels\Model\Storefront\Caption;
use KramKit\ProductLabels\Plugin\PublicPage;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Escaper;
use Magento\Framework\Module\Manager;
use Magento\Framework\View\Helper\SecureHtmlRenderer;
use Magento\Framework\View\Layout;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\NullLogger;
use PHPUnit\Framework\TestCase;

class PublicPageTest extends TestCase
{
    private const BASE = [
        'recipe' => 'collection', 'groups' => [], 'conditions' => [], 'start' => 0, 'end' => 0,
        'url' => '', 'detail' => '', 'image' => '', 'translations' => [], 'surfaces' => ['list', 'widget']
    ];

    public function testPublicRenderingIsLimitedToTimelessPublicCopy(): void
    {
        self::assertTrue(PublicPage::shareable(self::BASE));
        foreach ([
            ['groups' => [0]], ['recipe' => 'sale'], ['recipe' => 'low_stock'], ['start' => 1],
            ['end' => time() + 30], ['conditions' => ['all' => []]], ['url' => '/terms'],
            ['image' => 'image.jpg'], ['surfaces' => ['product', 'minicart']],
            ['detail' => '0'], ['translations' => [2 => ['detail' => 'Members only']]]
        ] as $change) {
            self::assertFalse(PublicPage::shareable($change + self::BASE));
        }
    }

    public function testOnlyAProvenSelectionOnlyProductCanPostponeItsFirstRequest(): void
    {
        $product = '<span hidden data-kramkit-label-product="17" data-kramkit-label-surface="product"'
            . ' data-kramkit-label-configurable="1"></span>';
        $loader = '<!--kramkit:loader-->dynamic<script data-kramkit-runtime defer src="example.js"></script>'
            . '<!--/kramkit:loader-->';
        $child = ['variant' => 'selected', 'surfaces' => ['product']];
        $parent = ['variant' => 'parent', 'surfaces' => ['product']];
        $other = ['variant' => 'auto', 'surfaces' => ['list']];
        foreach ([
            [[$child], false, false, true],
            [[$child, $other], false, false, true],
            [[$child, $parent], false, false, false],
            [[['variant' => 'auto'] + $parent], false, false, false],
            [[$child], true, false, false],
            [[$child], false, true, false],
            [[], false, false, false],
        ] as [$rules, $insights, $multiple, $wait]) {
            $store = $this->createStub(Store::class);
            $store->method('getId')->willReturn(1);
            $stores = $this->createStub(StoreManagerInterface::class);
            $stores->method('getStore')->willReturn($store);
            $config = $this->createStub(ScopeConfigInterface::class);
            $config->method('isSetFlag')->willReturnCallback(
                static fn (string $path): bool => $insights || str_ends_with($path, '/static_rendering')
            );
            $publications = $this->createMock(Publication::class);
            if ($insights) {
                $publications->expects(self::never())->method('active');
            } elseif (!$multiple) {
                $publications->expects(self::once())->method('active')->with(1, [17])->willReturn($rules);
                $publications->expects($rules ? self::never() : self::once())->method('hasAny')->with(1)
                    ->willReturn(false);
            } else {
                $publications->expects(self::once())->method('active')->with(1)->willReturn($rules);
            }
            $layout = $this->createStub(Layout::class);
            $block = $this->createMock(Loader::class);
            $block->expects($wait ? self::once() : self::never())->method('watch')->with([17], []);
            $block->method('getData')->willReturn(true);
            $layout->method('getBlock')->willReturn($block);
            $renderer = $this->createMock(SecureHtmlRenderer::class);
            $renderer->expects($wait ? self::once() : self::never())->method('renderTag')
                ->with('script', [], self::stringContains('document.importNode'), false)
                ->willReturn('<script>activate()</script>');
            $plugin = new PublicPage(
                $stores, $this->createStub(RequestInterface::class), $this->createStub(Manager::class),
                $config, $publications, $this->createStub(StaticFacts::class), $this->createStub(Engine::class),
                $this->createStub(Caption::class), $renderer,
                $this->createStub(Escaper::class), new NullLogger()
            );
            $style = '<style data-kramkit-style="1" data-kramkit-store-code="one">.kpl-badge{color:red}</style>';
            $html = $style . $product . ($multiple ? $product : '') . $loader;
            $result = $plugin->afterGetOutput($layout, $html);
            self::assertSame($wait, str_contains($result, 'data-kramkit-await-selection="1"'));
            self::assertSame($wait, str_contains($result, '<template data-kramkit-gallery>' . $style . '<script data-kramkit-runtime'));
            self::assertSame(1, substr_count($result, $style));
            self::assertSame((bool)$rules, str_contains($result, 'dynamic'));
        }
    }

    public function testOnlyUnrelatedSkuRulesCanBeSkippedOnACompleteSimplePage(): void
    {
        $public = ['id' => 1, 'categories' => [], 'skus' => ['POSTER'], 'all_products' => false] + self::BASE;
        $sale = ['id' => 2, 'recipe' => 'sale', 'skus' => ['SHOE'], 'groups' => [1]] + $public;
        $html = '<span hidden data-kramkit-label-product="17" data-kramkit-label-surface="product"'
            . ' data-kramkit-label-configurable="0"></span><!--kramkit:loader-->dynamic<!--/kramkit:loader-->';
        $public['surfaces'] = $sale['surfaces'] = ['product'];
        $page = [17 => ['sku' => 'POSTER', 'type' => 'simple']];
        foreach ([
            [$sale, $page, true],
            [$sale, [17 => ['sku' => 'SHOE', 'type' => 'simple']], false],
            [$sale, [], false],
            [$sale, null, false],
            [['all_products' => true] + $sale, $page, false],
            [['categories' => [3]] + $sale, $page, false],
            [['surfaces' => ['minicart']] + $sale, $page, false],
            [['skus' => []] + $sale, $page, false],
        ] as [$rule, $rows, $static]) {
            $store = $this->createStub(Store::class);
            $store->method('getId')->willReturn(1);
            $stores = $this->createStub(StoreManagerInterface::class);
            $stores->method('getStore')->willReturn($store);
            $config = $this->createStub(ScopeConfigInterface::class);
            $config->method('isSetFlag')->willReturnCallback(
                static fn (string $path): bool => $path === 'kramkit_productlabels/general/static_rendering'
            );
            $modules = $this->createStub(Manager::class);
            $modules->method('isEnabled')->willReturn(false);
            $publication = $this->createStub(Publication::class);
            $publication->method('active')->willReturn([$public, $rule]);
            $facts = $this->createStub(StaticFacts::class);
            $facts->method('load')->willReturn($rows);
            $engine = $this->createMock(Engine::class);
            $engine->expects($static ? self::once() : self::never())->method('prepare')->with([$public])->willReturn([]);
            $engine->method('decide')->willReturn(['labels' => []]);
            $loader = $this->createMock(Loader::class);
            $loader->expects($static ? self::once() : self::never())->method('watch')->with([17], []);
            $layout = $this->createStub(Layout::class);
            $layout->method('getBlock')->willReturn($loader);
            $plugin = new PublicPage(
                $stores, $this->createStub(RequestInterface::class), $modules, $config, $publication, $facts,
                $engine, $this->createStub(Caption::class), $this->createStub(SecureHtmlRenderer::class),
                $this->createStub(Escaper::class), new NullLogger()
            );
            $result = $plugin->afterGetOutput($layout, $html);
            if ($static) {
                self::assertStringContainsString('data-kramkit-static="1"', $result);
                self::assertStringNotContainsString('dynamic', $result);
            } else {
                self::assertSame($html, $result);
            }
        }
    }

    public function testOnlyValidatedDesignTokensAndEscapedTextReachTheSlot(): void
    {
        $escaper = $this->createStub(Escaper::class);
        $escaper->method('escapeHtml')->willReturnCallback(static fn ($text) => htmlspecialchars($text));
        $renderer = new Caption($escaper);
        $css = [];
        $slot = $renderer->render([
            'text' => '<b>Jardin & Forêt</b>', 'short_text' => 'Forêt', 'style' => 'unsafe',
            'color' => '#ffffff', 'foreground' => '#eeeeee', 'scale' => 100, 'position' => 'top-end',
            'border' => 2, 'inset' => 5, 'radius' => 7,
        ], true, $css);
        self::assertStringNotContainsString('<b>', $slot);
        self::assertStringContainsString('&lt;b&gt;Jardin &amp; Forêt', $slot);
        self::assertStringContainsString('kpl-badge--pill', $slot);
        self::assertStringContainsString('aria-hidden="true"', $slot);
        self::assertStringContainsString('--kpl-foreground:#000000;', implode($css));
        self::assertStringContainsString('border-radius:7px;', implode($css));
        self::assertStringContainsString('--kpl-inset:5px;', implode($css));
    }
}
