<?php

declare(strict_types=1);

namespace KramKit\ProductLabels\Test\Unit;

use KramKit\ProductLabels\Block\Order\FrozenNotes;
use KramKit\ProductLabels\Model\Campaigns;
use KramKit\ProductLabels\Model\Config;
use KramKit\ProductLabels\Model\Order\AppendEmailNotes;
use KramKit\ProductLabels\Model\Order\EmailNotes;
use KramKit\ProductLabels\Model\Order\EmailRules;
use KramKit\ProductLabels\Model\Order\EmailSnapshot;
use KramKit\ProductLabels\Observer\CommitOrderEmailNotes;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Adapter\DuplicateException;
use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Item as QuoteItem;
use Magento\Sales\Block\Order\Email\Items;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Item as OrderItem;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ReflectionClass;

class OrderEmailNotesTest extends TestCase
{
    private const NOW = 1735689600;

    private const RULE = [
        'campaign_id' => 7, 'revision' => 3, 'audience' => 'guest',
        'skus' => ['Care-01'], 'text' => 'Wash at 30°C with similar colours.',
    ];

    private const LIVE = [
        'id' => 7, 'revision' => 3, 'recipe' => 'manual', 'family' => 'care',
        'all_products' => false, 'categories' => [], 'conditions' => [], 'groups' => [0],
        'stores' => [2], 'surfaces' => ['checkout'], 'skus' => ['Care-01'], 'exclude' => [],
        'start' => self::NOW - 60, 'end' => self::NOW + 60,
    ];

    public function testRulesRequireAnExplicitStoreAcknowledgmentAndUnambiguousAudience(): void
    {
        $rules = EmailRules::parse($this->definition(), 2);
        self::assertSame('Wash at 30°C with similar colours.', $rules['guest']['Care-01']['text']);
        self::assertNull(EmailRules::parse($this->definition(), 3));
        self::assertNull(EmailRules::parse($this->definition([self::RULE], false), 2));
        self::assertNull(EmailRules::parse($this->definition([self::RULE, ['audience' => 'all'] + self::RULE]), 2));
        self::assertNull(EmailRules::parse($this->definition([['text' => '<img src=x>'] + self::RULE]), 2));
        self::assertNull(EmailRules::parse($this->definition([['text' => 'Open https://example.com'] + self::RULE]), 2));
        self::assertNull(EmailRules::parse($this->definition([['text' => 'Copy {amount}'] + self::RULE]), 2));
        self::assertNotNull(EmailRules::parse($this->definition([self::RULE, ['audience' => 'registered'] + self::RULE]), 2));
    }

    public function testMatchingAtConversionFreezesWordingAndCommitConsumesItOnce(): void
    {
        [$order, $quote] = $this->purchase();
        $capture = $this->capture();
        $capture->prepare($order, $quote, self::NOW);
        $order->setEntityId(121);
        $store = $this->createMock(EmailNotes::class);
        $store->expects($this->once())->method('insert')->with(121, 2, [
            ['product' => 'Café cotton', 'text' => self::RULE['text']],
        ]);
        $observer = new CommitOrderEmailNotes($capture, $store, new NullLogger());
        $event = new Observer(['event' => new Event(['order' => $order])]);
        $observer->execute($event);
        $observer->execute($event);
    }

    public function testStoreAudienceAndPurchasedSkuAreCheckedBeforeRecordCreation(): void
    {
        $fixtures = [
            $this->purchase(['store_id' => 3]),
            $this->purchase(['customer_is_guest' => 0, 'customer_id' => 9]),
            $this->purchase([], ['sku' => 'Care-02']),
            $this->purchase([], ['product_type' => 'configurable']),
            $this->purchase([], [], ['sku' => 'Care-02']),
            $this->purchase([], [], ['product_id' => 99]),
        ];
        foreach ($fixtures as [$order, $quote]) {
            $capture = $this->capture();
            $capture->prepare($order, $quote, self::NOW);
            self::assertNull($capture->take($order));
        }
        [$order, $quote] = $this->purchase();
        $capture = $this->capture(false);
        $capture->prepare($order, $quote, self::NOW);
        self::assertNull($capture->take($order));
    }

    public function testUnpublishedOrIneligibleCampaignNeverProducesPostPurchaseCopy(): void
    {
        [$order, $quote] = $this->purchase();
        foreach ([
            ['revision' => 4], ['recipe' => 'sale'], ['family' => 'offer'], ['groups' => [4]],
            ['surfaces' => ['list']], ['all_products' => true], ['exclude' => ['Care-01']],
            ['conditions' => ['eq' => ['field' => 'material', 'value' => 'cotton']]], ['end' => self::NOW],
        ] as $changes) {
            $capture = $this->capture(true, $changes + self::LIVE);
            $capture->prepare($order, $quote, self::NOW);
            self::assertNull($capture->take($order));
        }
    }

    public function testOrderEmailAppendsFrozenContentAndFormattingFailuresLeaveNativeHtml(): void
    {
        $order = $this->createStub(Order::class);
        $order->method('getEntityId')->willReturn('121');
        $order->method('getStoreId')->willReturn('2');
        $notes = $this->createMock(FrozenNotes::class);
        $notes->expects($this->exactly(4))->method('setData')->willReturnSelf();
        $notes->method('toHtml')->willReturnCallback(static function () {
            static $rendered = false;
            if ($rendered) {
                throw new \RuntimeException('Read unavailable');
            }
            $rendered = true;
            return '<p>Frozen copy</p>';
        });
        $items = $this->createStub(Items::class);
        $items->method('getChildBlock')->willReturn($notes);
        $items->method('getOrder')->willReturn($order);
        $plugin = new AppendEmailNotes(new NullLogger());
        self::assertSame('<table></table><p>Frozen copy</p>', $plugin->afterToHtml($items, '<table></table>'));
        self::assertSame('<table></table>', $plugin->afterToHtml($items, '<table></table>'));
    }

    public function testInsertNeverUpdatesAnExistingRecord(): void
    {
        $rows = [['product' => 'Order item', 'text' => 'Fixed text']];
        $adapter = $this->createMock(AdapterInterface::class);
        $adapter->expects($this->once())->method('insert')->with('prefix_kramkit_label_order_email', [
            'order_id' => 121, 'store_id' => 2, 'notes' => json_encode($rows, JSON_THROW_ON_ERROR),
        ])->willThrowException(new DuplicateException('Record already exists'));
        $adapter->expects($this->never())->method('update');
        $resources = $this->createMock(ResourceConnection::class);
        $resources->expects($this->once())->method('getConnection')->with('sales')->willReturn($adapter);
        $resources->method('getTableName')->willReturn('prefix_kramkit_label_order_email');
        (new EmailNotes($resources))->insert(121, 2, $rows);
    }

    private function definition(array $rules = [self::RULE], bool $confirmed = true): string
    {
        return json_encode(['store_id' => 2, 'confirmed_informational' => $confirmed, 'rules' => $rules], JSON_THROW_ON_ERROR);
    }

    private function capture(bool $enabled = true, array $campaign = self::LIVE): EmailSnapshot
    {
        $config = $this->createStub(Config::class);
        $config->method('enabled')->willReturn(true);
        $settings = $this->createStub(ScopeConfigInterface::class);
        $settings->method('isSetFlag')->willReturn($enabled);
        $settings->method('getValue')->willReturn($this->definition());
        $campaigns = $this->createStub(Campaigns::class);
        $campaigns->method('active')->willReturn([$campaign]);
        return new EmailSnapshot($config, $settings, $campaigns);
    }

    private function purchase(array $orderFields = [], array $itemFields = [], array $originalFields = []): array
    {
        $item = (new ReflectionClass(OrderItem::class))->newInstanceWithoutConstructor();
        $item->setData($itemFields + [
            'sku' => 'Care-01', 'product_type' => 'simple', 'qty_ordered' => 1,
            'store_id' => 2, 'product_id' => 6, 'quote_item_id' => 55, 'name' => 'Café cotton',
        ]);
        $order = (new ReflectionClass(Order::class))->newInstanceWithoutConstructor();
        $order->setData($orderFields + ['store_id' => 2, 'quote_id' => 54, 'customer_is_guest' => 1, 'customer_group_id' => 0]);
        $order->setItems([$item]);
        $original = (new ReflectionClass(QuoteItem::class))->newInstanceWithoutConstructor();
        $original->setData($originalFields + ['sku' => 'Care-01', 'product_type' => 'simple', 'product_id' => 6]);
        $quote = new class ($original) extends Quote {
            public function __construct(private readonly QuoteItem $item)
            {
            }

            public function getId()
            {
                return 54;
            }

            public function getItemById($itemId)
            {
                return $itemId === 55 ? $this->item : false;
            }
        };
        $quote->setData(['store_id' => 2, 'customer_is_guest' => 1, 'customer_group_id' => 0]);
        return [$order, $quote];
    }
}
