<?php
declare(strict_types=1);

use KramKit\ProductLabels\Model\Decision\Prices;
use KramKit\ProductLabels\Model\Engine;
use KramKit\ProductLabels\Model\Facts;
use KramKit\ProductLabels\Model\Validator;
use Magento\Catalog\Helper\Data as Catalog;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\Config;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\InventorySalesApi\Api\Data\SalesChannelInterface;
use Magento\InventorySalesApi\Api\StockResolverInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Tax\Model\Config as TaxConfig;

if (PHP_SAPI !== 'cli' || ($argv[1] ?? '') !== '--disposable' || !is_file('app/bootstrap.php')) {
    fwrite(STDERR, "Run from an isolated Magento root with --disposable [Default Stock store] [custom stock store].\n");
    exit(1);
}
require 'app/bootstrap.php';

class CommercialFixtureConfig extends Config
{
    public array $overrides = [];

    public function getValue($path = null, $scope = ScopeConfigInterface::SCOPE_TYPE_DEFAULT, $scopeCode = null)
    {
        $key = $scopeCode instanceof Store ? $scopeCode->getId() : $scopeCode;
        if (in_array($scope, ['store', 'stores'], true) && is_numeric($key)
            && isset($this->overrides[(int)$key][$path])
        ) {
            return $this->overrides[(int)$key][$path];
        }
        return parent::getValue($path, $scope, $scopeCode);
    }
}


$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode('adminhtml');
$dbResource = $om->get(ResourceConnection::class);
$db = $dbResource->getConnection();
$table = $dbResource->getTableName(...);
$stores = $om->get(StoreManagerInterface::class);
$first = (int)($argv[2] ?? 1);
$second = (int)($argv[3] ?? 2);
$scopeA = $stores->getStore($first);
$scopeB = $stores->getStore($second);
$websiteA = (int)$scopeA->getWebsiteId();
$websiteB = (int)$scopeB->getWebsiteId();
$nativeStocks = $om->get(StockResolverInterface::class);
$stockA = $nativeStocks->execute(SalesChannelInterface::TYPE_WEBSITE, $scopeA->getWebsite()->getCode())->getStockId();
$stockB = $nativeStocks->execute(SalesChannelInterface::TYPE_WEBSITE, $scopeB->getWebsite()->getCode())->getStockId();
$stockIndex = 'inventory_stock_' . $stockB;
$base = $scopeA->getBaseCurrencyCode();
$foreign = $base === 'EUR' ? 'USD' : 'EUR';
$source = $db->fetchOne($db->select()->from($table('inventory_source_stock_link'), ['source_code'])
    ->where('stock_id = ?', $stockB)->where('source_code <> ?', 'default')->limit(1));
if ($websiteA === $websiteB || $stockA !== 1 || $stockB <= 1 || !$source
    || !$db->isTableExists($table($stockIndex)) || !in_array($base, ['USD', 'EUR'], true)
    || $scopeB->getBaseCurrencyCode() !== $base
) {
    throw new RuntimeException('The lab must have distinct websites using the same USD or EUR base currency on Default Stock and an indexed custom stock.');
}

$config = $om->get(CommercialFixtureConfig::class);
foreach ([$first => 1, $second => 2] as $id => $mode) {
    $config->overrides[$id] = [
        'tax/display/type' => $mode, 'tax/calculation/price_includes_tax' => 0,
        'tax/defaults/country' => 'US', 'tax/defaults/region' => 0, 'tax/defaults/postcode' => '*',
        'tax/weee/enable' => 0, 'general/locale/code' => 'en_US',
    ];
}
// A compiled object graph does not honor runtime preference changes.
$tax = $om->create(TaxConfig::class, ['scopeConfig' => $config]);
$prices = $om->create(Prices::class, [
    'config' => $config,
    'tax' => $tax,
    'catalog' => $om->create(Catalog::class, ['taxConfig' => $tax]),
]);

$add = static function (string $name, array $data) use ($db, $table): int {
    $target = $table($name);
    $db->insert($target, $data);
    return (int)$db->lastInsertId($target);
};
$checks = 0;
$check = static function (bool $success, string $message) use (&$checks): void {
    if (!$success) {
        throw new RuntimeException($message);
    }
    ++$checks;
};
$prefix = 'KKT-' . bin2hex(random_bytes(5)) . '-';
$target = $table('catalog_product_entity');
$rates = $table('directory_currency_rate');
$taxClasses = $db->fetchPairs($db->select()->from($table('customer_group'), ['customer_group_id', 'tax_class_id'])
    ->where('customer_group_id IN (?)', [0, 1, 2]));
$check(count($taxClasses) === 3, 'Fixture requires Magento groups 0, 1 and 2.');
$entity = $db->fetchRow($db->select()->from($table('eav_entity_type'), ['entity_type_id', 'default_attribute_set_id'])
    ->where('entity_type_code = ?', 'catalog_product'));
$attributeCodes = ['status', 'visibility', 'name', 'price', 'special_price', 'tax_class_id', 'links_purchased_separately'];
$attributeIds = $db->fetchPairs($db->select()->from($table('eav_attribute'), ['attribute_code', 'attribute_id'])
    ->where('entity_type_id = ?', $entity['entity_type_id'])->where('attribute_code IN (?)', $attributeCodes));
$check(count($attributeCodes) === count($attributeIds), 'Required catalog attributes are missing.');
$rateSelect = $db->select()->from($rates, ['rate'])->where('currency_from = ?', $base)->where('currency_to = ?', $foreign);
$originalRate = $db->fetchOne($rateSelect);
$facts = $om->create(Facts::class, ['prices' => $prices]);
$engine = $om->get(Engine::class);
$validator = $om->get(Validator::class);
$scope = static fn (int $store, ?string $currency = null, int $group = 0, array $selection = []): array => [
    'store' => $store, 'currency' => $currency ?? $base, 'group' => $group, 'selection' => $selection,
    'time' => time(), 'surface' => 'product', 'preview' => true,
];
$evaluate = static function (array $rules, array $ids, array $context) use ($facts, $engine): array {
    $results = [];
    foreach ($facts->load($ids, $context, $rules) as $id => $fact) {
        $results[$id] = ['fact' => $fact, 'decision' => $engine->evaluate($rules, $fact, $context)];
    }
    return $results;
};

$db->beginTransaction();
try {
    $db->insertOnDuplicate($rates, ['currency_from' => $base, 'currency_to' => $foreign, 'rate' => 0.8], ['rate']);
    $class = $add('tax_class', ['class_name' => $prefix . 'Product', 'class_type' => 'PRODUCT']);
    $taxRule = $add('tax_calculation_rule', [
        'code' => $prefix . 'Rule', 'priority' => 0, 'position' => 0, 'calculate_subtotal' => 0,
    ]);
    $rate = $add('tax_calculation_rate', [
        'code' => $prefix . 'Rate', 'tax_country_id' => 'US', 'tax_region_id' => 0, 'tax_postcode' => '*', 'rate' => 20,
    ]);
    foreach (array_unique($taxClasses) as $customerClass) {
        $db->insert($table('tax_calculation'), [
            'tax_calculation_rate_id' => $rate, 'tax_calculation_rule_id' => $taxRule,
            'product_tax_class_id' => $class, 'customer_tax_class_id' => $customerClass,
        ]);
    }

    $products = [
        'stock' => ['simple', 80, 3, 8],
        'virtual' => ['virtual', 80, 3, 8],
        'download' => ['downloadable', 80, 3, 8],
        'paid-link' => ['downloadable', 80, 3, 8],
        'grouped' => ['grouped', null, 0, 0],
        'bundle' => ['bundle', null, 0, 0],
        'configured' => ['configurable', null, 0, 0],
        'discounted' => ['simple', 80, 3, 8],
        'full' => ['simple', null, 3, 8],
        'required' => ['simple', 80, 3, 8],
        'backorders' => ['simple', 80, 2, 2],
        'unmanaged' => ['simple', 80, 2, 2],
    ];
    $ids = $skus = [];
    foreach ($products as $key => [$type, $special, $qtyA, $qtyB]) {
        $sku = $skus[$key] = $prefix . $key;
        $isChild = in_array($key, ['discounted', 'full'], true);
        $productId = $ids[$key] = $add('catalog_product_entity', [
            'attribute_set_id' => $entity['default_attribute_set_id'], 'type_id' => $type, 'sku' => $sku,
            'has_options' => (int)in_array($key, ['paid-link', 'required'], true),
            'required_options' => (int)in_array($key, ['paid-link', 'required'], true),
        ]);
        $db->insertMultiple($table('catalog_product_website'), [
            ['product_id' => $productId, 'website_id' => $websiteA],
            ['product_id' => $productId, 'website_id' => $websiteB],
        ]);
        foreach (['status' => 1, 'visibility' => $isChild ? 1 : 4, 'tax_class_id' => $class,
            'links_purchased_separately' => (int)($key === 'paid-link')] as $attribute => $value) {
            $db->insert($table('catalog_product_entity_int'), [
                'attribute_id' => $attributeIds[$attribute], 'store_id' => 0, 'entity_id' => $productId, 'value' => $value,
            ]);
        }
        $db->insert($table('catalog_product_entity_varchar'), [
            'attribute_id' => $attributeIds['name'], 'store_id' => 0, 'entity_id' => $productId, 'value' => $sku,
        ]);
        foreach (array_filter(['price' => 100, 'special_price' => $special], static fn ($value) => $value !== null) as $attribute => $value) {
            $db->insert($table('catalog_product_entity_decimal'), [
                'attribute_id' => $attributeIds[$attribute], 'store_id' => 0, 'entity_id' => $productId, 'value' => $value,
            ]);
        }
        foreach ([$websiteA, $websiteB] as $website) {
            foreach ([0, 1, 2] as $group) {
                $final = $key === 'stock' && $group === 1 ? 70 : ($special ?? 100);
                $db->insert($table('catalog_product_index_price'), [
                    'entity_id' => $productId, 'customer_group_id' => $group, 'website_id' => $website,
                    'tax_class_id' => $class, 'price' => 100, 'final_price' => $final,
                    'min_price' => $key === 'configured' ? 80 : $final, 'max_price' => $final,
                ]);
            }
        }
        if (!$qtyA || !$qtyB) {
            continue;
        }
        $db->insert($table('cataloginventory_stock_item'), [
            'product_id' => $productId, 'stock_id' => 1, 'qty' => $qtyA, 'is_in_stock' => 1,
            'manage_stock' => (int)($key !== 'unmanaged'), 'use_config_manage_stock' => 0,
            'backorders' => (int)($key === 'backorders'), 'use_config_backorders' => 0,
            'min_qty' => 0, 'use_config_min_qty' => 0,
        ]);
        $db->insert($table('cataloginventory_stock_status'), [
            'product_id' => $productId, 'website_id' => 0, 'stock_id' => 1, 'qty' => $qtyA, 'stock_status' => 1,
        ]);
        $db->insertMultiple($table('inventory_source_item'), [
            ['source_code' => 'default', 'sku' => $sku, 'quantity' => $qtyA, 'status' => 1],
            ['source_code' => $source, 'sku' => $sku, 'quantity' => $qtyB, 'status' => 1],
        ]);
        $db->insert($table($stockIndex), ['sku' => $sku, 'quantity' => $qtyB, 'is_salable' => 1]);
    }

    foreach ([1 => [1, 70], 2 => [2, 60]] as $group => [$quantity, $value]) {
        $db->insert($table('catalog_product_entity_tier_price'), [
            'entity_id' => $ids['stock'], 'all_groups' => 0, 'customer_group_id' => $group,
            'qty' => $quantity, 'value' => $value, 'website_id' => 0,
        ]);
    }
    foreach (['discounted', 'full'] as $key) {
        $db->insert($table('catalog_product_super_link'), ['product_id' => $ids[$key], 'parent_id' => $ids['configured']]);
        $db->insert($table('catalog_product_relation'), ['child_id' => $ids[$key], 'parent_id' => $ids['configured']]);
    }
    $db->insert($table('catalog_product_link'), [
        'product_id' => $ids['grouped'], 'linked_product_id' => $ids['stock'], 'link_type_id' => 3,
    ]);
    $option = $add('catalog_product_bundle_option', ['parent_id' => $ids['bundle'], 'required' => 1, 'type' => 'select']);
    $db->insert($table('catalog_product_bundle_selection'), [
        'option_id' => $option, 'parent_product_id' => $ids['bundle'], 'product_id' => $ids['stock'], 'selection_qty' => 1,
    ]);
    $paidOption = $add('catalog_product_option', ['product_id' => $ids['required'], 'type' => 'field', 'is_require' => 1]);
    $db->insert($table('catalog_product_option_title'), [
        'option_id' => $paidOption, 'store_id' => 0, 'title' => 'Fixture personalization',
    ]);
    $db->insert($table('catalog_product_option_price'), [
        'option_id' => $paidOption, 'store_id' => 0, 'price' => 5, 'price_type' => 'fixed',
    ]);
    foreach (['download', 'paid-link'] as $key) {
        $link = $add('downloadable_link', [
            'product_id' => $ids[$key], 'link_type' => 'url', 'link_url' => 'https://example.invalid/file',
        ]);
        if ($key === 'paid-link') {
            $db->insert($table('downloadable_link_price'), ['link_id' => $link, 'website_id' => $websiteA, 'price' => 10]);
        }
    }

    $rules = [];
    foreach ([
        'sale' => '{percent}% off', 'amount' => '{amount} saved', 'manual' => 'Fixture pick',
        'low_stock' => 'Limited availability', 'sold_out' => 'Unavailable',
    ] as $recipe => $text) {
        $rules[$recipe] = ['id' => count($rules) + 1] + $validator->normalize([
            'name' => 'Fixture ' . $recipe, 'recipe' => $recipe, 'text' => $text, 'stores' => [$first, $second],
            'all_products' => true, 'threshold' => 4,
        ]);
    }
    $load = static function (string $recipe, array $productIds, array $context) use ($evaluate, $rules): array {
        return $evaluate([$rules[$recipe]], $productIds, $context);
    };
    $isShown = static fn (array $loaded, string $key): bool => !empty($loaded[$ids[$key]]['decision']['labels']);
    $read = static fn (array $loaded, string $key): array => $loaded[$ids[$key]]['fact'] ?? [];
    $why = static function (array $loaded, string $key) use ($ids, $read): string {
        $fact = array_intersect_key($read($loaded, $key), array_flip(['salable', 'purchasable', 'regular_minor', 'final_minor', 'amount_minor']));
        return json_encode([$loaded[$ids[$key]]['decision']['trace'] ?? [], $fact], JSON_THROW_ON_ERROR);
    };
    $baseSale = $load('sale', array_values($ids), $scope($first));
    foreach (['stock', 'virtual', 'download'] as $key) {
        $check($isShown($baseSale, $key) && ($read($baseSale, $key)['amount_minor'] ?? null) === 2000,
            'A comparable ' . $key . ' price was missing or wrong: ' . $why($baseSale, $key));
    }
    foreach (['configured', 'grouped', 'bundle', 'paid-link', 'required'] as $key) {
        $check(!$isShown($baseSale, $key), 'Ambiguous offer shown on ' . $key . '.');
    }
    $manual = $load('manual', array_values($ids), $scope($first));
    foreach (['virtual', 'download', 'configured', 'grouped', 'bundle'] as $key) {
        $check($isShown($manual, $key), 'Static merchandising missing on ' . $key . '.');
    }
    $selected = $load('sale', [$ids['configured']], $scope($first, $base, 0, [$ids['configured'] => $ids['discounted']]));
    $full = $load('sale', [$ids['configured']], $scope($first, $base, 0, [$ids['configured'] => $ids['full']]));
    $invalid = $load('sale', [$ids['configured']], $scope($first, $base, 0, [$ids['configured'] => $ids['stock']]));
    $check($isShown($selected, 'configured') && !$isShown($full, 'configured')
        && ($read($invalid, 'configured')['invalid_selection'] ?? false), 'Configurable price selection isolation failed.');

    $converted = $load('amount', [$ids['stock']], $scope($second, $foreign));
    $convertedFact = $read($converted, 'stock');
    $check($isShown($converted, 'stock') && ($convertedFact['regular_minor'] ?? null) === 9600
        && ($convertedFact['final_minor'] ?? null) === 7680 && ($convertedFact['amount_minor'] ?? null) === 1920,
        'Currency conversion or the 20% price display tax did not produce 96.00 / 76.80: ' . json_encode(
            array_intersect_key($convertedFact, array_flip(['regular_minor', 'final_minor', 'amount_minor'])), JSON_THROW_ON_ERROR
        ));
    $tier = $load('sale', [$ids['stock']], $scope($first, $base, 1));
    $higherQty = $load('sale', [$ids['stock']], $scope($first, $base, 2));
    $check(($read($tier, 'stock')['amount_minor'] ?? null) === 3000 && ($read($higherQty, 'stock')['amount_minor'] ?? null) === 2000,
        'The group-specific quantity-one tier or higher-quantity exclusion did not match.');

    $low = $load('low_stock', [$ids['stock'], $ids['backorders'], $ids['unmanaged']], $scope($first));
    $lowOther = $load('low_stock', [$ids['stock']], $scope($second, $foreign));
    $check($isShown($low, 'stock') && !$isShown($lowOther, 'stock'), 'Stock thresholds crossed between websites.');
    $check(!$isShown($low, 'backorders') && !$isShown($low, 'unmanaged'),
        'Low stock was claimed for backordered or unmanaged inventory.');
    $reserve = static function (float $quantity) use ($db, $table, $stockB, $skus, $prefix): void {
        $db->insert($table('inventory_reservation'), [
            'stock_id' => $stockB, 'sku' => $skus['stock'], 'quantity' => $quantity,
            'metadata' => json_encode(['event_type' => $prefix], JSON_THROW_ON_ERROR),
        ]);
    };
    $reserve(-7);
    $last = $load('low_stock', [$ids['stock']], $scope($second, $foreign));
    $check($isShown($last, 'stock') && ($read($last, 'stock')['stock_qty'] ?? null) === 1.0,
        'The custom stock did not expose the last available unit.');
    $reserve(-1);
    $soldOut = $load('sold_out', [$ids['stock']], $scope($second, $foreign));
    $saleFirst = $load('sale', [$ids['stock']], $scope($first));
    $check($isShown($soldOut, 'stock') && $isShown($saleFirst, 'stock'), 'Custom stock depletion crossed website boundaries.');
    $reserve(8);
    $check($isShown($load('sale', [$ids['stock']], $scope($second, $foreign)), 'stock'),
        'Reservation compensation did not restore the offer.');
    $db->delete($table('inventory_source_item'), ['source_code = ?' => $source, 'sku = ?' => $skus['stock']]);
    $db->update($table($stockIndex), ['quantity' => 0, 'is_salable' => 0], ['sku = ?' => $skus['stock']]);
    $check(!$isShown($load('sale', [$ids['stock']], $scope($second, $foreign)), 'stock')
        && $isShown($load('sale', [$ids['stock']], $scope($first)), 'stock'),
        'Removing the custom source did not withdraw its offer independently.');
} finally {
    $db->rollBack();
}
$check(!$db->fetchOne($db->select()->from($target, ['entity_id'])->where('sku LIKE ?', $prefix . '%')),
    'Rollback left a fixture product.');
$check($originalRate === $db->fetchOne($rateSelect), 'Rollback changed the original currency rate.');
$check(!$db->fetchOne($db->select()->from($table($stockIndex), ['sku'])->where('sku LIKE ?', $prefix . '%')),
    'Rollback left a custom stock index row.');
echo $checks, " Magento commercial checks passed. Fixture rolled back.\n";
