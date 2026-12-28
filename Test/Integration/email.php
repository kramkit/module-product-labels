<?php

declare(strict_types=1);

use KramKit\ProductLabels\Model\Campaigns;
use KramKit\ProductLabels\Model\Config as LabelsConfig;
use KramKit\ProductLabels\Model\Order\EmailNotes;
use KramKit\ProductLabels\Model\Order\EmailSnapshot;
use KramKit\ProductLabels\Model\Storage\Publication;
use KramKit\ProductLabels\Model\Validator;
use KramKit\ProductLabels\Observer\CommitOrderEmailNotes;
use KramKit\ProductLabels\Observer\PrepareOrderEmailNotes;
use Magento\Catalog\Model\ProductFactory;
use Magento\Email\Model\TemplateFactory;
use Magento\Framework\App\Area;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\Config;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\Event\ConfigInterface as EventConfig;
use Magento\Framework\Event\Invoker\InvokerDefault;
use Magento\Framework\Event\Manager as EventManager;
use Magento\Framework\Event\ObserverFactory;
use Magento\Framework\Model\Context;
use Magento\Framework\ObjectManagerInterface;
use Magento\Quote\Model\Quote\Item\ToOrderItem;
use Magento\Quote\Model\Quote\ItemFactory as QuoteItemFactory;
use Magento\Quote\Model\QuoteFactory;
use Magento\Sales\Model\OrderFactory;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

if (PHP_SAPI !== 'cli' || ($argv[1] ?? '') !== '--disposable' || !is_file('app/bootstrap.php')) {
    fwrite(STDERR, "Run from an isolated Magento root with --disposable [store ID] [other store ID].\n");
    exit(1);
}
require 'app/bootstrap.php';

class OrderEmailFixtureFailure extends RuntimeException
{
}

class OrderEmailFixtureConfig extends Config
{
    public array $overrides = [];

    public function getValue($path = null, $scope = ScopeConfigInterface::SCOPE_TYPE_DEFAULT, $scopeCode = null)
    {
        if (is_numeric($scopeCode) && in_array($scope, ['store', 'stores'], true)
            && isset($this->overrides[(int)$scopeCode][$path])
        ) {
            return $this->overrides[(int)$scopeCode][$path];
        }
        return parent::getValue($path, $scope, $scopeCode);
    }
}

try {
    $om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
    $config = $om->get(OrderEmailFixtureConfig::class);
    $state = $om->get(State::class);
    $state->setAreaCode(Area::AREA_ADMINHTML);
    $resource = $om->get(ResourceConnection::class);
    $db = $resource->getConnection();
    $table = $resource->getTableName(...);
    if ($db !== $resource->getConnection('sales') || $db->getTransactionLevel() !== 0) {
        throw new OrderEmailFixtureFailure('The fixture requires idle, shared default and sales database connections.');
    }

    $stores = $om->get(StoreManagerInterface::class);
    $storeId = (int)($argv[2] ?? 1);
    $otherId = (int)($argv[3] ?? 2);
    $store = $stores->getStore($storeId);
    $other = $stores->getStore($otherId);
    if ($storeId < 1 || $otherId < 1 || $storeId === $otherId || !$store->getIsActive() || !$other->getIsActive()) {
        throw new OrderEmailFixtureFailure('Choose two distinct active storefront store views.');
    }

    $checks = 0;
    $check = static function (bool $success, string $message) use (&$checks): void {
        if (!$success) {
            throw new OrderEmailFixtureFailure($message);
        }
        ++$checks;
    };

    // Use installed observers and native dispatch. Other modules' inventory and export hooks are outside this fixture.
    $registered = new class ($om->get(EventConfig::class)) implements EventConfig {
        private const OBSERVERS = [
            'sales_model_service_quote_submit_before' => 'kramkit_product_labels_prepare_order_email',
            'sales_order_save_commit_after' => 'kramkit_product_labels_commit_order_email',
        ];

        public function __construct(private readonly EventConfig $source)
        {
        }

        public function getObservers($eventName): array
        {
            $name = self::OBSERVERS[$eventName] ?? null;
            if ($name === null) {
                return [];
            }
            $observers = array_filter($this->source->getObservers($eventName), static fn (array $observer): bool =>
                $observer['name'] === $name && empty($observer['disabled']));
            if (count($observers) !== 1) {
                throw new OrderEmailFixtureFailure('The installed module did not register an expected order email observer.');
            }
            return $observers;
        }
    };

    $notes = $om->get(EmailNotes::class);
    $snapshot = new EmailSnapshot(new LabelsConfig($config), $config, $om->get(Campaigns::class));
    $logger = $om->get(LoggerInterface::class);
    $factory = new class ($om, [
        PrepareOrderEmailNotes::class => new PrepareOrderEmailNotes($snapshot, $logger),
        CommitOrderEmailNotes::class => new CommitOrderEmailNotes($snapshot, $notes, $logger),
    ]) extends ObserverFactory {
        public function __construct(ObjectManagerInterface $objectManager, private readonly array $observers)
        {
            parent::__construct($objectManager);
        }

        public function get($className)
        {
            return $this->observers[$className] ?? throw new OrderEmailFixtureFailure('Unexpected email observer.');
        }
    };
    $events = new EventManager(new InvokerDefault($factory, $state, $logger), $registered);
    $context = $om->create(Context::class, ['eventDispatcher' => $events]);
    $quotes = $om->get(QuoteFactory::class);
    $items = $om->get(QuoteItemFactory::class);
    $products = $om->get(ProductFactory::class);
    $converter = $om->get(ToOrderItem::class);
    $orders = $om->get(OrderFactory::class);
    $templates = $om->get(TemplateFactory::class);
    $publication = $om->get(Publication::class);
    $prefix = 'KPL-E-' . bin2hex(random_bytes(6));
    $sku = $prefix . '-cotton';
    $name = 'Café <Cotton> & Care';
    $originalCopy = 'Wash with similar colours & dry flat.';
    $updatedCopy = 'Use the alternate fixture wording.';
    $currency = $store->getBaseCurrencyCode();
    $sequence = 0;

    $makeOrder = static function (int $scope, string $itemSku, ?int $customer = null) use (
        $quotes, $items, $products, $converter, $orders, $context, $events, $db, $table,
        $prefix, $name, $currency, &$sequence
    ): array {
        $number = ++$sequence;
        $recipient = [
            'customer_is_guest' => $customer === null ? 1 : 0,
            'customer_id' => $customer,
            'customer_group_id' => $customer === null ? 0 : 1,
        ];
        $quoteId = 1000000000 + $number;
        $quote = $quotes->create()->setData($recipient + ['entity_id' => $quoteId, 'store_id' => $scope]);
        $product = $products->create()->setData(['entity_id' => 1000000000, 'type_id' => 'simple']);
        $quoteItem = $items->create()->setData([
            'item_id' => 200 + $number, 'product' => $product, 'product_id' => $product->getId(),
            'product_type' => 'simple', 'sku' => $itemSku, 'name' => $name, 'qty' => 1, 'store_id' => $scope,
            'price' => 25, 'calculation_price' => 25, 'base_calculation_price' => 25,
            'product_order_options' => ['info_buyRequest' => ['qty' => 1]],
        ])->setQuote($quote);
        $quote->setData('items_collection', [$quoteItem]);
        $item = $converter->convert($quoteItem);
        $orderData = $recipient + [
            'increment_id' => $prefix . '-' . $number, 'quote_id' => $quoteId, 'store_id' => $scope,
            'state' => 'new', 'status' => 'pending', 'is_virtual' => 0, 'send_email' => 0, 'email_sent' => 0,
            'customer_firstname' => 'Fixture', 'customer_lastname' => 'Buyer',
            'base_currency_code' => $currency, 'order_currency_code' => $currency,
            'store_currency_code' => $currency, 'global_currency_code' => $currency,
            'grand_total' => 25, 'subtotal' => 25, 'base_subtotal' => 25, 'base_grand_total' => 25,
        ];
        $order = $orders->create(['context' => $context]);
        $order->setData($orderData)->setItems([$item])->setCanSendNewEmailFlag(false);
        $events->dispatch('sales_model_service_quote_submit_before', ['quote' => $quote, 'order' => $order]);

        $target = $table('sales_order');
        $db->insert($target, $orderData);
        $orderId = (int)$db->lastInsertId($target);
        $db->insert($table('sales_order_item'), [
            'order_id' => $orderId, 'quote_item_id' => $item->getQuoteItemId(), 'store_id' => $scope,
            'product_type' => $item->getProductType(), 'product_id' => $item->getProductId(),
            'product_options' => '{}', 'sku' => $item->getSku(), 'name' => $item->getName(),
            'qty_ordered' => 1, 'price' => 25, 'base_price' => 25, 'row_total' => 25, 'base_row_total' => 25,
        ]);
        // Exercise the native model callback without committing fixture data or notifying a sender.
        $order->setEntityId($orderId)->afterCommitCallback();
        return [$order, $orderData];
    };

    $render = static function (array $case) use ($templates, $stores): string {
        [$order, $data] = $case;
        $store = $stores->getStore((int)$order->getStoreId());
        $template = $templates->create();
        $template->setId($data['customer_is_guest'] ? 'sales_email_order_guest_template' : 'sales_email_order_template');
        return $template->setOptions(['area' => Area::AREA_FRONTEND, 'store' => $store->getId()])
            ->setVars([
                'order' => $order, 'order_id' => $order->getEntityId(), 'store' => $store,
                'order_data' => ['customer_name' => 'Fixture Buyer', 'is_not_virtual' => true, 'email_customer_note' => ''],
                'created_at_formatted' => '1 January 2027',
                'formattedBillingAddress' => '', 'formattedShippingAddress' => '', 'payment_html' => '',
            ])->processTemplate();
    };

    $db->beginTransaction();
    try {
        $definition = $om->get(Validator::class)->normalize([
            'name' => 'Order email fixture', 'recipe' => 'manual', 'family' => 'care',
            'text' => 'Care instructions', 'surfaces' => ['checkout'], 'stores' => [$storeId], 'skus' => [$sku],
        ]);
        $json = json_encode($definition, JSON_THROW_ON_ERROR);
        $campaignTable = $table('kramkit_label_campaign');
        $db->insert($campaignTable, [
            'external_key' => $prefix, 'version' => 3, 'status' => 'active', 'draft' => $json, 'live' => $json,
            'live_revision' => 3, 'author' => 'Fixture', 'updated_at' => gmdate('Y-m-d H:i:s'),
        ]);
        $campaign = (int)$db->lastInsertId($campaignTable);
        $publication->replace($campaign, 3, $definition);

        $enable = 'kramkit_productlabels/order_email/enabled';
        $rules = 'kramkit_productlabels/order_email/rules';
        $setRules = static function (string $text, string $audience = 'all', int $revision = 3) use (
            $config, $storeId, $rules, $sku, $campaign
        ): void {
            $config->overrides[$storeId][$rules] = json_encode([
                'store_id' => $storeId, 'confirmed_informational' => true,
                'rules' => [[
                    'campaign_id' => $campaign, 'revision' => $revision, 'audience' => $audience,
                    'skus' => [$sku], 'text' => $text,
                ]],
            ], JSON_THROW_ON_ERROR);
        };
        $config->overrides[$storeId] = ['kramkit_productlabels/general/enabled' => 1, $enable => 0];
        $config->overrides[$otherId] = ['kramkit_productlabels/general/enabled' => 1, $enable => 1];
        $setRules($originalCopy);
        $config->overrides[$otherId][$rules] = $config->overrides[$storeId][$rules];

        $escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $expected = $escape($originalCopy);
        $withoutNotes = static function (array $case, int $scope, string $message) use ($render, $notes, $expected, $check): void {
            $check($notes->read((int)$case[0]->getEntityId(), $scope) === [], $message);
            $html = $render($case);
            $check(str_contains($html, 'email-items') && !str_contains($html, $expected),
                'Native items or negative email content did not match expectations.');
        };

        $withoutNotes($makeOrder($storeId, $sku), $storeId, 'Disabled capture wrote a snapshot.');
        $config->overrides[$storeId][$enable] = 1;
        $withoutNotes($makeOrder($otherId, $sku), $otherId, 'A different store received the snapshot.');
        $withoutNotes($makeOrder($storeId, $prefix . '-other'), $storeId, 'An unrelated SKU received the snapshot.');
        $setRules($originalCopy, 'registered');
        $withoutNotes($makeOrder($storeId, $sku), $storeId, 'A guest received a registered-only snapshot.');
        $setRules($originalCopy, 'all', 2);
        $withoutNotes($makeOrder($storeId, $sku), $storeId, 'A stale campaign revision produced a snapshot.');

        $setRules($originalCopy);
        $guest = $makeOrder($storeId, $sku);
        $guestId = (int)$guest[0]->getEntityId();
        $saved = [['product' => $name, 'text' => $originalCopy]];
        $check($notes->read($guestId, $storeId) === $saved, 'The native order commit did not save the exact snapshot.');
        $check($notes->read($guestId, $otherId) === [], 'The snapshot leaked into a different store read.');
        $initial = $render($guest);
        $check(str_contains($initial, 'email-items') && str_contains($initial, $escape($name)),
            'Native order items or escaped product name are missing.');
        $check(substr_count($initial, $expected) === 1 && !str_contains($initial, $originalCopy),
            'The first guest confirmation did not include one escaped snapshot.');

        $customerTable = $table('customer_entity');
        $db->insert($customerTable, [
            'website_id' => $store->getWebsiteId(), 'store_id' => $storeId, 'group_id' => 1,
            'email' => strtolower($prefix) . '@example.invalid', 'firstname' => 'Fixture', 'lastname' => 'Buyer',
        ]);
        $registeredOrder = $makeOrder($storeId, $sku, (int)$db->lastInsertId($customerTable));
        $check(substr_count($render($registeredOrder), $expected) === 1, 'The registered template did not render the snapshot.');

        $setRules($updatedCopy);
        $config->overrides[$storeId][$enable] = 0;
        $check(substr_count($render($guest), $expected) === 1, 'Changed or disabled rules altered a saved confirmation.');
        $db->update($campaignTable, ['status' => 'paused', 'live' => null], ['id = ?' => $campaign]);
        $publication->replace($campaign, 4, null);
        $guest[0]->afterCommitCallback();
        $delayed = $render($guest);
        $check(str_contains($delayed, 'email-items') && substr_count($delayed, $expected) === 1
            && !str_contains($delayed, $updatedCopy), 'The later render changed the original snapshot.');
        $check($notes->read($guestId, $storeId) === $saved, 'Another commit modified the snapshot.');
        $config->overrides[$storeId][$enable] = 1;
        $withoutNotes($makeOrder($storeId, $sku), $storeId, 'The paused campaign produced a new snapshot.');
        $check($db->getTransactionLevel() === 1, 'The disposable transaction was not preserved.');
    } finally {
        if ($db->getTransactionLevel() > 0) {
            $db->rollBack();
        }
    }

    $check($notes->read($guestId, $storeId) === [], 'The snapshot survived rollback.');
    $check(!$db->fetchOne($db->select()->from($table('sales_order'), 'entity_id')
        ->where('increment_id LIKE ?', $prefix . '-%')->limit(1)), 'A synthetic order survived rollback.');
    $check(!$db->fetchOne($db->select()->from($campaignTable, 'id')
        ->where('external_key = ?', $prefix)), 'The synthetic campaign survived rollback.');
    $check(!$db->fetchOne($db->select()->from($customerTable, 'entity_id')
        ->where('email = ?', strtolower($prefix) . '@example.invalid')), 'The synthetic customer survived rollback.');
    echo "Order email integration passed {$checks} checks. HTML rendered in memory and fixture rows rolled back.\n";
} catch (OrderEmailFixtureFailure $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(1);
} catch (Throwable $error) {
    fwrite(STDERR, sprintf("Order email integration failed with %s at %s:%d.\n",
        get_class($error), basename($error->getFile()), $error->getLine()));
    exit(1);
}
