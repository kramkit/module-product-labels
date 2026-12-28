<?php
declare(strict_types=1);

use KramKit\CatalogPermissions\Model\RuleRepository;
use KramKit\ProductLabels\Model\Campaigns;
use KramKit\ProductLabels\Model\Resolver;
use KramKit\ProductLabels\Model\Review;
use KramKit\ProductLabels\Model\Storefront\Batch;
use KramKit\ProductLabels\Model\Storefront\ThemeTicket;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Module\Manager;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

if (PHP_SAPI !== 'cli' || ($argv[1] ?? '') !== '--disposable' || !is_file('app/bootstrap.php') || empty($argv[2])) {
    exit("Run in an isolated store with both pricing and permissions enabled. Supply --disposable SALE-SKU [store].\n");
}
require 'app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode('frontend');
$manager = $om->get(StoreManagerInterface::class);
$store = $manager->getStore((int)($argv[3] ?? 1));
$manager->setCurrentStore($store);
$storeId = (int)$store->getId();
$website = (int)$store->getWebsiteId();
$modules = $om->get(Manager::class);
$config = $om->get(ScopeConfigInterface::class);
foreach ([
    'KramKit_CustomerSpecificPricing' => 'kramkit_customer_pricing/general/enabled',
    'KramKit_CatalogPermissions' => 'catalog/kramkit_catalogpermissions/enabled',
] as $module => $setting) {
    if (!$modules->isEnabled($module) || !$config->isSetFlag($setting, ScopeInterface::SCOPE_STORE, $storeId)) {
        throw new RuntimeException("Enable $module and $setting for the disposable store $storeId before testing.");
    }
}
$resource = $om->get(ResourceConnection::class);
$db = $resource->getConnection();
$table = $resource->getTableName(...);
$sku = $argv[2];
$product = (int)$db->fetchOne($db->select()->from($table('catalog_product_entity'), 'entity_id')->where('sku = ?', $sku));
$rules = $om->get(RuleRepository::class);
if (!$product || $rules->all() || $db->fetchOne($db->select()->from($table('customer_entity'), 'entity_id')->limit(1))) {
    throw new RuntimeException('This fixture requires a discounted product, no permission rules and no customers.');
}
$campaigns = $om->get(Campaigns::class);
$review = $om->get(Review::class);
$before = $campaigns->active($storeId);
if ($before) {
    throw new RuntimeException('The isolation store must have no active campaigns, including informational captions.');
}
$checkCount = 0;
$check = static function (bool $ok, string $message) use (&$checkCount): void {
    if (!$ok) {
        throw new RuntimeException($message);
    }
    ++$checkCount;
};
$context = ['store' => $storeId, 'surface' => 'product', 'time' => time()];
$resolve = static function (int $buyer) use ($om, $context, $product): array {
    $identity = new class ($buyer) implements UserContextInterface {
        public function __construct(private readonly int $buyer)
        {
        }
        public function getUserId(): int
        {
            return $this->buyer;
        }
        public function getUserType(): int
        {
            return $this->buyer ? self::USER_TYPE_CUSTOMER : self::USER_TYPE_GUEST;
        }
    };
    $resolver = $om->create(Resolver::class, ['user' => $identity]);
    return array_column((new Batch($resolver))->resolve([
        ['product' => $product, 'surface' => 'product']
    ], $context, true)['rows'][0]['labels'], 'text');
};
$label = 'Verified {percent}%';
$db->beginTransaction();
try {
    $people = [];
    foreach (['First','Second'] as $name) {
        $db->insert($table('customer_entity'), [
            'website_id' => $website, 'store_id' => $storeId, 'group_id' => 1,
            'email' => bin2hex(random_bytes(10)) . '@example.invalid', 'firstname' => $name, 'lastname' => 'Buyer',
        ]);
        $people[] = (int)$db->lastInsertId($table('customer_entity'));
    }
    [$first, $second] = $people;
    $row = $campaigns->save([
        'name' => 'Audience test', 'recipe' => 'sale', 'text' => $label, 'stores' => [$storeId],
        'groups' => [1], 'skus' => [$sku], 'priority' => -999999, 'family' => 'offer',
    ], 0, 0, 'Editor');
    $token = static fn (array $row) => $review->compare($row['draft'], $row['id'], $context + ['group' => 1])['token'];
    $approved = $campaigns->action($row['id'], 1, 'approve', 'Reviewer', 0, $token($row));
    $check($approved['approved'] && $approved['approved_by'] === 'Reviewer', 'Second reviewer failed.');
    $live = $campaigns->action($row['id'], 2, 'publish', 'Publisher', 0, $token($approved));
    $guest = $resolve(0);
    $public = $resolve($second);
    $check(str_starts_with($public[0] ?? '', 'Verified ') && $resolve($first) === $public && $guest !== $public,
        'The group-specific offer did not match both group members.');
    $db->insert($table('kramkit_customer_price'), [
        'website_id' => $website, 'customer_id' => $first, 'product_id' => $product,
        'currency_code' => $store->getBaseCurrencyCode(), 'min_qty' => 1, 'price_type' => 'fixed', 'price_value' => 3
    ]);
    $check($resolve($first) === [], 'An agreement holder received a public saving.');
    $check($resolve($second) === $public && $resolve(0) === $guest, 'A buyer-specific restriction escaped its buyer.');
    $rules->saveMany([[
        'name' => 'Restricted price', 'status' => 'active', 'store_ids' => [$storeId],
        'target' => 'skus', 'skus' => [$sku], 'variants' => 'exact', 'action' => 'price',
        'customer_ids' => [$second], 'external_id' => 'SAMPLE-PRICE'
    ]]);
    $check($resolve($second) === [], 'Price-hidden buyer received a public saving.');
    $check($resolve(0) === $guest && $resolve($first) === [], 'A private decision leaked on repeated access.');
    $tickets = $om->get(ThemeTicket::class);
    $ticket = $tickets->issue($storeId, $product, [['text' => 'Example']]);
    $check($tickets->consume($ticket, $storeId + 1, $product) === null, 'Preview escaped its store.');
    $check($tickets->consume($ticket, $storeId, $product + 1) === null, 'Preview escaped its product.');
    $check($tickets->consume($ticket, $storeId, $product)['labels'][0]['text'] === 'Example', 'Preview missing.');
    $check(!$tickets->consume($ticket, $storeId, $product), 'Preview token could be replayed.');
    $changed = $campaigns->save($live['draft'], $row['id'], 3, 'Editor');
    $check(!$changed['approved'], 'Editing a draft kept the second approval.');
    try {
        $campaigns->action($row['id'], 4, 'approve', 'Editor', 0, $token($changed));
        throw new RuntimeException('A draft author could self-approve.');
    } catch (LocalizedException $e) {
        $check(str_contains($e->getMessage(), 'different operator'), 'Unexpected rejection: ' . $e->getMessage());
    }
} finally {
    $db->rollBack();
}
$check($campaigns->active($storeId) === $before, 'The fixture changed the live publication.');
$check(!$db->fetchOne($db->select()->from($table('customer_entity'), 'entity_id')->limit(1)), 'Customers remained.');
echo $checkCount, " isolation and approval checks passed. Fixture rolled back.\n";
