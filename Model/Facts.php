<?php
declare(strict_types=1);

namespace KramKit\ProductLabels\Model;

use KramKit\ProductLabels\Model\Decision\Access;
use KramKit\ProductLabels\Model\Decision\AttributeCatalog;
use KramKit\ProductLabels\Model\Decision\Conditions;
use KramKit\ProductLabels\Model\Decision\Inventory;
use KramKit\ProductLabels\Model\Decision\Prices;
use KramKit\ProductLabels\Model\Decision\SignalMetrics;
use KramKit\ProductLabels\Model\Decision\SignalSnapshot;
use KramKit\ProductLabels\Model\Storage\StaticFacts;
use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\EntityManager\MetadataPool;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

class Facts
{
    private const ATTRIBUTES = [
        'name', 'status', 'visibility', 'news_from_date', 'news_to_date',
        'price', 'special_price', 'special_from_date', 'special_to_date', 'tax_class_id',
        'required_options', 'has_options', 'links_purchased_separately', 'msrp',
    ];

    public function __construct(
        private readonly StoreManagerInterface $stores,
        private readonly ResourceConnection $resources,
        private readonly MetadataPool $metadata,
        private readonly CollectionFactory $products,
        private readonly AttributeCatalog $attributes,
        private readonly TimezoneInterface $timezone,
        private readonly Conditions $conditions,
        private readonly Access $access,
        private readonly Inventory $inventory,
        private readonly Prices $prices,
        private readonly SignalSnapshot $signals,
        private readonly StaticFacts $staticFacts,
        private readonly LoggerInterface $logger
    ) {
    }

    public function load(array $productIds, array $context, array $campaigns): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $productIds), static fn (int $id): bool => $id > 0)));
        if (!$ids || empty($context['store'])) {
            return [];
        }
        try {
            $store = $this->stores->getStore((int)$context['store']);
            if (!$store instanceof Store || !$store->isActive() || !(int)$store->getWebsiteId()) {
                return [];
            }
            $context += [
                'group' => 0, 'currency' => $store->getCurrentCurrencyCode(), 'selection' => [],
                'surface' => 'list', 'time' => time(), 'buyer' => 0,
            ];
            $fast = $this->staticFacts->load($ids, $context, $campaigns, $store);
            if ($fast !== null) {
                return $fast;
            }

            $children = $this->children($ids);
            $expanded = $ids;
            foreach ($children as $family) {
                array_push($expanded, ...$family);
            }
            $expanded = array_values(array_unique($expanded));
            $actions = $this->access->actions($expanded, $context);
            $allowed = array_keys(array_filter($actions, static fn (string $action): bool =>
                in_array($action, ['allow', 'price', 'cart'], true)));
            if (!$allowed) {
                return [];
            }
            $dependencies = $this->conditions->dependencies($campaigns);
            $attributes = $this->attributes->available($this->conditions->attributeCodes($campaigns));
            $collection = $this->products->create();
            $collection->setStoreId((int)$store->getId())
                ->addWebsiteFilter([(int)$store->getWebsiteId()])
                ->addIdFilter($allowed)
                ->addAttributeToFilter('status', Status::STATUS_ENABLED)
                ->addAttributeToSelect(array_merge(self::ATTRIBUTES, array_keys($attributes)));
            $filterStock = $this->staticFacts->joinListingStock($collection->getSelect(), $store, $context, 'e');
            if (!empty($context['preview'])) {
                $collection->addAttributeToSelect('thumbnail');
                // The simulated audience was already checked above.
                $collection->setFlag('kramkit_permissions_applied', true);
            }
            $collection->load()->addCategoryIds();
            $products = $collection->getItems();
            if (!$products) {
                return [];
            }
            $assigned = $this->attributeSets($attributes, $products);
            $needed = $this->evidenceProducts($ids, $products, $children, $actions, $campaigns, $context);
            $withPrice = $this->access->privatePrices($store, (int)$context['buyer'], array_keys($needed['price']));
            $blockedPrices = $withPrice;
            foreach ($needed['price'] as $id => $product) {
                if ($this->access->priceMayBeHidden($store, $product->getMsrp())) {
                    $blockedPrices[$id] = true;
                }
            }
            $priceProducts = array_diff_key($needed['price'], $blockedPrices);
            if ($priceProducts) {
                $collection->addTierPriceDataByGroupId((int)$context['group']);
            }
            $stockProducts = $needed['stock'];
            $dependencies['quantity_ids'] = array_fill_keys(array_keys($needed['quantity']), true);
            $dependencies['restock_ids'] = array_keys($needed['restock']);
            $stock = $this->inventory->load($stockProducts, $store, $dependencies, $context);
            $price = $this->prices->load($priceProducts, $store, $context);
            $signals = array_intersect(SignalMetrics::RECIPES, array_column($campaigns, 'recipe'))
                ? $this->signals->load((int)$store->getId(), array_values(array_intersect($ids, array_keys($products))))
                : [];
            $zone = $this->timezone->scopeDate((int)$store->getId(), $context['time'], true)->getTimezone();
            $media = $this->media($store);

            $facts = [];
            foreach ($products as $id => $product) {
                $facts[$id] = $this->fact(
                    $product,
                    $attributes,
                    $assigned[(int)$product->getAttributeSetId()] ?? [],
                    $zone,
                    $actions[$id],
                    isset($blockedPrices[$id]),
                    $media
                ) + ($stock[$id] ?? []) + ($price[$id] ?? []);
            }

            $result = [];
            foreach ($ids as $id) {
                // Only filter requested cards. Children have independent selection and salability checks.
                if (!isset($facts[$id]) || !$facts[$id]['visible']
                    || ($filterStock && !$products[$id]->getData('kpl_indexed_stock'))
                ) {
                    continue;
                }
                $fact = $facts[$id];
                $fact['signals'] = $signals[$id] ?? [];
                $selection = $context['selection'][$id] ?? null;
                $variants = [];
                if ($fact['type'] === 'configurable') {
                    foreach ($children[$id] ?? [] as $childId) {
                        if (($actions[$childId] ?? null) === 'allow' && isset($facts[$childId])
                            && empty($facts[$childId]['required_options']) && $fact['can_buy']
                        ) {
                            // A non-public simple can be displayed only as a genuine selectable option.
                            $variants[$childId] = $facts[$childId];
                            $variants[$childId]['visible'] = true;
                            if (!$fact['price_visible']) {
                                $variants[$childId]['price_visible'] = false;
                                foreach (['regular_minor', 'final_minor', 'amount_minor', 'percent', 'formatted_amount'] as $key) {
                                    unset($variants[$childId][$key]);
                                }
                            }
                            $this->conditionFacts($variants[$childId]);
                        }
                    }
                    $fact = $this->combine($fact, $variants, $price[$id]['index'] ?? []);
                }
                $fact['variants'] = $variants;
                $fact['invalid_selection'] = $selection !== null && !isset($variants[$selection]);
                $fact['selected_id'] = $selection;
                $this->conditionFacts($fact);
                $result[$id] = $fact;
            }
            return $result;
        } catch (\Throwable $exception) {
            $this->logger->warning('Product Labels could not verify catalog facts.', ['exception' => $exception]);
            return [];
        }
    }

    private function evidenceProducts(
        array $ids,
        array $products,
        array $children,
        array $actions,
        array $campaigns,
        array $context
    ): array {
        $result = ['price' => [], 'stock' => [], 'quantity' => [], 'restock' => []];
        if (in_array($context['surface'], Engine::QUOTE_SURFACES, true)) {
            return $result;
        }
        $rules = [];
        foreach ($campaigns as $campaign) {
            $dependencies = $this->conditions->dependencies([$campaign]);
            if ($dependencies['stock']
                && in_array($context['store'], $campaign['stores'], true)
                && (!$campaign['groups'] || in_array($context['group'], $campaign['groups'], true))
                && in_array($context['surface'], $campaign['surfaces'], true)
                && $campaign['start'] <= $context['time']
                && (!$campaign['end'] || $campaign['end'] > $context['time'])
            ) {
                $rules[] = [
                    $campaign['all_products'], array_fill_keys($campaign['skus'], true),
                    array_fill_keys($campaign['categories'], true), array_keys(array_filter($dependencies)),
                ];
            }
        }
        if (!$rules) {
            return $result;
        }
        foreach ($ids as $id) {
            if (!isset($products[$id]) || ($actions[$id] ?? null) !== 'allow') {
                continue;
            }
            $family = [];
            $skus = $categories = [];
            foreach (array_merge([$id], $children[$id] ?? []) as $member) {
                if (isset($products[$member]) && ($actions[$member] ?? null) === 'allow') {
                    $product = $products[$member];
                    $family[$member] = $product;
                    $skus[$product->getSku()] = true;
                    $categories += array_fill_keys($product->getCategoryIds(), true);
                }
            }
            foreach ($rules as [$all, $chosenSkus, $chosenCategories, $kinds]) {
                if ($all || array_intersect_key($skus, $chosenSkus) || array_intersect_key($categories, $chosenCategories)) {
                    foreach ($kinds as $kind) {
                        $result[$kind] += $family;
                    }
                }
            }
        }
        return $result;
    }

    private function children(array $ids): array
    {
        $connection = $this->resources->getConnection();
        $field = $this->metadata->getMetadata(ProductInterface::class)->getLinkField();
        $rows = $connection->fetchAll($connection->select()->from(
            ['items' => $this->resources->getTableName('catalog_product_super_link')],
            ['product_id']
        )->joinInner(
            ['parent' => $this->resources->getTableName('catalog_product_entity')],
            'parent.' . $connection->quoteIdentifier($field) . ' = items.parent_id',
            ['parent_id' => 'entity_id']
        )->where('parent.entity_id IN (?)', $ids)->where('parent.type_id = ?', 'configurable'));
        $children = [];
        foreach ($rows as $row) {
            $children[(int)$row['parent_id']][] = (int)$row['product_id'];
        }
        return $children;
    }

    private function attributeSets(array $attributes, array $products): array
    {
        if (!$attributes || !$products) {
            return [];
        }
        $attributeIds = [];
        foreach ($attributes as $code => $attribute) {
            $attributeIds[(int)$attribute->getAttributeId()] = $code;
        }
        $setIds = array_unique(array_map(static fn (Product $product): int => (int)$product->getAttributeSetId(), $products));
        $connection = $this->resources->getConnection();
        $rows = $connection->fetchAll($connection->select()->from(
            $this->resources->getTableName('eav_entity_attribute'),
            ['attribute_set_id', 'attribute_id']
        )->where('attribute_set_id IN (?)', $setIds)->where('attribute_id IN (?)', array_keys($attributeIds)));
        $sets = [];
        foreach ($rows as $row) {
            $sets[(int)$row['attribute_set_id']][] = $attributeIds[(int)$row['attribute_id']];
        }
        return $sets;
    }

    private function fact(
        Product $product,
        array $attributes,
        array $assigned,
        \DateTimeZone $zone,
        string $action,
        bool $priceHidden,
        string $media
    ): array {
        $conditions = [
            'sku' => (string)$product->getSku(), 'type' => (string)$product->getTypeId(),
            'attribute_set' => (int)$product->getAttributeSetId(),
            'category' => array_map('intval', $product->getCategoryIds()),
        ];
        foreach ($assigned as $code) {
            $input = $attributes[$code]->getFrontendInput();
            $value = $product->getData($code);
            $conditions['attribute:' . $code] = match (true) {
                $value === null || $value === '' => null,
                $input === 'boolean' => (bool)$value,
                $input === 'select' => (int)$value,
                $input === 'multiselect' => array_map('intval', explode(',', (string)$value)),
                $input === 'text' && $attributes[$code]->getBackendType() === 'decimal'
                    => is_numeric($value) ? (float)$value : null,
                default => is_scalar($value) ? (string)$value : null,
            };
        }

        return [
            'id' => (int)$product->getId(), 'sku' => (string)$product->getSku(),
            'name' => (string)$product->getName(), 'type' => (string)$product->getTypeId(),
            'categories' => $conditions['category'], 'conditions' => $conditions,
            'visible' => in_array((int)$product->getVisibility(), [
                Visibility::VISIBILITY_IN_CATALOG, Visibility::VISIBILITY_IN_SEARCH, Visibility::VISIBILITY_BOTH,
            ], true),
            'can_buy' => $action === 'allow',
            'price_visible' => in_array($action, ['allow', 'cart'], true) && !$priceHidden,
            'required_options' => (bool)$product->getRequiredOptions(),
            'new_from' => $this->date($product->getNewsFromDate(), $zone),
            'new_to' => $this->date($product->getNewsToDate(), $zone, true),
            'store_timezone' => $zone->getName(),
            'media_url' => $media, 'thumbnail' => (string)$product->getData('thumbnail'),
        ];
    }

    private function combine(array $parent, array $variants, array $index): array
    {
        if (!$variants) {
            return $parent;
        }
        foreach (['salable', 'purchasable'] as $kind) {
            $value = false;
            foreach ($variants as $variant) {
                if (($variant[$kind] ?? null) === true) {
                    $value = true;
                    break;
                }
                if (!isset($variant[$kind])) {
                    $value = null;
                }
            }
            $parent[$kind] = $value;
        }
        $available = array_filter($variants, static fn (array $child): bool => ($child['purchasable'] ?? false) === true);
        $known = count(array_filter($variants, static fn (array $child): bool => isset($child['purchasable'])));
        $parent['stock_until'] = $this->earliest(array_column($variants, 'stock_until'));
        $quantities = array_filter(array_column($available, 'stock_qty'), static fn ($value): bool => $value !== null);
        if ($available && $known === count($variants) && count($quantities) === count($available)) {
            $parent['stock_qty'] = array_sum($quantities);
        }
        if (!$available || $known !== count($variants) || $parent['required_options'] || !$index || !$parent['price_visible']) {
            return $parent;
        }

        $first = reset($available);
        if (!isset($first['base_regular'], $first['base_final'], $first['regular_minor'], $first['final_minor'])
            || !is_numeric($index['min_price']) || !is_numeric($index['max_price'])
            || abs((float)$index['min_price'] - $first['base_final']) > 0.0001
            || abs((float)$index['max_price'] - $first['base_final']) > 0.0001
        ) {
            return $parent;
        }
        $keys = ['regular_minor', 'final_minor', 'percent', 'amount_minor', 'formatted_amount'];
        foreach ($available as $variant) {
            if (!$variant['price_visible'] || !isset($variant['base_final'])) {
                return $parent;
            }
            foreach ($keys as $key) {
                if (($variant[$key] ?? null) !== ($first[$key] ?? null)) {
                    return $parent;
                }
            }
        }
        foreach ($keys as $key) {
            $parent[$key] = $first[$key];
        }
        $ends = array_unique(array_column($available, 'offer_end'));
        $parent['offer_end'] = count($ends) === 1 ? (int)reset($ends) : 0;
        $parent['price_until'] = $this->earliest(array_column($available, 'price_until'));
        return $parent;
    }

    private function conditionFacts(array &$fact): void
    {
        foreach (['regular_price' => 'regular_minor', 'final_price' => 'final_minor', 'discount_amount' => 'amount_minor'] as $field => $key) {
            if (isset($fact[$key])) {
                $fact['conditions'][$field] = $fact[$key] / 100;
            }
        }
        if (isset($fact['percent'])) {
            $fact['conditions']['discount_percent'] = $fact['percent'];
        }
        if (isset($fact['salable'])) {
            $fact['conditions']['stock_status'] = $fact['salable'] ? 'in_stock' : 'out_of_stock';
        }
        if (isset($fact['stock_qty'])) {
            $fact['conditions']['stock_qty'] = $fact['stock_qty'];
        }
    }

    private function earliest(array $times): int
    {
        $times = array_filter($times);
        return $times ? min($times) : 0;
    }

    private function date(mixed $value, \DateTimeZone $zone, bool $end = false): int
    {
        if (!is_string($value) || !preg_match('/\A\d{4}-\d{2}-\d{2}(?: \d{2}:\d{2}:\d{2})?\z/D', $value)
            || str_starts_with($value, '0000-')
        ) {
            return 0;
        }
        $date = new \DateTimeImmutable(substr($value, 0, 10), $zone);
        return ($end ? $date->modify('+1 day') : $date)->getTimestamp();
    }

    private function media(Store $store): string
    {
        $url = $store->getBaseUrl(UrlInterface::URL_TYPE_MEDIA, true);
        $parts = parse_url($url);
        return $parts !== false && in_array($parts['scheme'] ?? '', ['https', 'http'], true)
            && isset($parts['host']) && !isset($parts['user']) && !isset($parts['pass'])
            && !isset($parts['query']) && !isset($parts['fragment'])
            ? $url : '';
    }
}
