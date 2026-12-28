<?php
declare(strict_types=1);

namespace KramKit\ProductLabels\Model;

use KramKit\ProductLabels\Model\Storage\Publication;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;

/** Diagnostic comparison for selectable children of one storefront-visible parent. */
class VariantReview
{
    public const PAGE_SIZE = 20;

    public function __construct(
        private readonly Review $review,
        private readonly Publication $publication,
        private readonly Facts $facts,
        private readonly Engine $engine,
        private readonly ResourceConnection $resource,
        private readonly StoreManagerInterface $stores
    ) {
    }

    public function inspect(array $data, int $id, array $context, string $sku, string $query, string $filter, int $offset): array
    {
        [$draft, $context] = $this->review->prepare($data, $id, $context);
        $sku = trim($sku);
        if ($sku === '' || mb_strlen($sku) > 64 || mb_strlen($query) > 100) {
            throw new LocalizedException(__('Enter a valid configurable parent SKU and search term.'));
        }
        $db = $this->resource->getConnection();
        $parentId = (int)$db->fetchOne($db->select()
            ->from(['p' => $this->resource->getTableName('catalog_product_entity')], ['entity_id'])
            ->joinInner(['w' => $this->resource->getTableName('catalog_product_website')],
                'w.product_id = p.entity_id', [])
            ->where('w.website_id = ?', (int)$this->stores->getStore($context['store'])->getWebsiteId())
            ->where('p.sku = ?', $sku)->where('p.type_id = ?', 'configurable'));
        if (!$parentId) {
            throw new LocalizedException(__('The configurable parent is unavailable in this store.'));
        }
        $context['selection'] = [];
        $before = $this->publication->active($context['store']);
        $after = array_values(array_filter($before, static fn (array $rule): bool => (int)$rule['id'] !== $id));
        $after[] = ['id' => $id] + $draft;
        // Request comparable native prices for this diagnostic even when no campaign uses price.
        // This synthetic rule is used only for fact dependencies and never for evaluation.
        $priceProbe = array_replace($draft, [
            'recipe' => 'sale', 'conditions' => [], 'all_products' => true, 'skus' => [], 'categories' => [],
            'stores' => [$context['store']], 'groups' => [], 'surfaces' => [$context['surface']],
            'start' => 0, 'end' => 0,
        ]);
        $loaded = $this->facts->load([$parentId], $context, array_merge($before, $after, [$priceProbe]));
        $fact = $loaded[$parentId] ?? null;
        if (!$fact || ($fact['type'] ?? '') !== 'configurable') {
            throw new LocalizedException(__('The configurable parent is unavailable in this store and audience.'));
        }
        $oldPlan = $this->engine->prepare($before);
        $newPlan = $this->engine->prepare($after);
        $rows = [];
        foreach ($fact['variants'] as $childId => $child) {
            $selected = $fact;
            $selected['selected_id'] = $childId;
            $old = $this->engine->decide($oldPlan, $selected, $context, false)['labels'];
            $new = $this->engine->decide($newPlan, $selected, $context, true);
            $trace = $new['trace'][$id] ?? ['status' => 'excluded', 'reason' => 'product_unavailable'];
            $winners = [];
            foreach ($new['trace'] as $campaignId => $decision) {
                if ($decision['status'] === 'shown') {
                    $winners[] = (int)$campaignId;
                }
            }
            $row = self::row($child, $old, $new['labels'], $trace, $winners, $context['currency']);
            $rows[] = $row;
        }
        return self::page($rows, $query, $filter, $offset) + ['parent' => $sku,
            'context' => array_intersect_key($context, array_flip(['store', 'group', 'surface', 'time', 'currency']))];
    }

    public static function page(array $rows, string $query, string $filter, int $offset): array
    {
        $rows = array_values(array_filter($rows, static fn (array $row): bool =>
            ($query === '' || mb_stripos($row['sku'] . "\n" . $row['name'], $query) !== false)
            && ($filter !== 'misses' || $row['status'] !== 'shown')));
        usort($rows, static fn (array $a, array $b): int => strnatcasecmp($a['sku'], $b['sku']));
        $offset = max(0, $offset);
        return ['rows' => array_slice($rows, $offset, self::PAGE_SIZE), 'total' => count($rows),
            'offset' => $offset, 'page_size' => self::PAGE_SIZE];
    }

    public static function row(array $child, array $before, array $after, array $trace, array $winners, string $currency): array
    {
        $prices = null;
        if (!empty($child['price_visible']) && isset($child['regular_minor'], $child['final_minor'])) {
            $prices = ['regular' => $child['regular_minor'] / 100, 'final' => $child['final_minor'] / 100,
                'currency' => $currency];
        }
        return ['sku' => (string)($child['sku'] ?? ''), 'name' => (string)($child['name'] ?? ''),
            'prices' => $prices, 'before' => array_column($before, 'text'), 'after' => array_column($after, 'text'),
            'status' => $trace['status'], 'reason' => $trace['reason'], 'winner' => $trace['winner'] ?? null,
            'winners' => $winners];
    }
}
