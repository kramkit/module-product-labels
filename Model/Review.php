<?php

declare(strict_types=1);

namespace KramKit\ProductLabels\Model;

use KramKit\ProductLabels\Model\Storage\Access;
use KramKit\ProductLabels\Model\Storage\Publication;
use KramKit\ProductLabels\Model\Storage\Records;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;

class Review
{
    private const BATCH_SIZE = 100;

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly StoreManagerInterface $stores,
        private readonly Access $access,
        private readonly Records $records,
        private readonly Publication $publication,
        private readonly Validator $validator,
        private readonly Facts $facts,
        private readonly Engine $engine
    ) {
    }

    public function compare(
        array $data,
        int $id,
        array $context,
        array $skus = [],
        int $limit = 24,
        int $offset = 0,
        array $focus = []
    ): array {
        [$draft, $context, $record] = $this->prepare($data, $id, $context);
        $result = $this->calculate(
            $draft, $id, $context, $skus, min(500, max(1, $limit)), max(0, $offset), focus: self::focus($focus)
        );
        $result['token'] = $skus ? '' : $this->issueToken($record, $draft, $context, $result);
        unset($result['digest']);
        return $result;
    }

    public static function focus(array $input): array
    {
        $focus = [];
        foreach (['status', 'reason', 'change'] as $field) {
            $value = $input[$field] ?? '';
            if (is_string($value) && preg_match('/\A[a-z_]{1,40}\z/', $value)) {
                $focus[$field] = $value;
            }
        }
        return $focus;
    }

    public function prepare(array $data, int $id, array $context): array
    {
        $draft = $this->validator->normalize($data);
        $this->records->checkScope($draft);
        return [$draft, $this->context($context), $id ? $this->records->get($id) : null];
    }

    public function workload(int $store): int
    {
        $db = $this->resource->getConnection();
        $website = (int)$this->stores->getStore($store)->getWebsiteId();
        return (int)$db->fetchOne($db->select()->from($this->resource->getTableName('catalog_product_website'), ['COUNT(*)'])
            ->where('website_id = ?', $website));
    }

    public function scan(array $draft, int $id, array $context, callable $saveBatch): ?array
    {
        $draft = $this->validator->normalize($draft);
        $this->records->checkScope($draft);
        if ($id) {
            $this->records->get($id);
        }
        return $this->calculate($draft, $id, $this->context($context), [], 0, 0, $saveBatch);
    }

    public function issueToken(?array $record, array $draft, array $context, array $result): string
    {
        if ($context['selection'] || !$record || !$result['shown']
            || $this->canonical($this->validator->normalize($record['draft'])) !== $this->canonical($draft)
        ) {
            return '';
        }
        $token = bin2hex(random_bytes(32));
        $this->resource->getConnection()->insert($this->resource->getTableName('kramkit_label_review'), [
            'token' => $token, 'campaign_id' => $record['id'], 'version' => $record['version'],
            'context' => json_encode([$context, []], JSON_THROW_ON_ERROR), 'digest' => $result['digest'],
            'products' => $result['products'],
            'expires_at' => gmdate('Y-m-d H:i:s', time() + 900)
        ]);
        return $token;
    }

    /** Check the saved evidence and its expiry without loading a product. */
    public function tickets(array $record, string $token): array
    {
        if (!preg_match('/\A[a-f0-9]{64}(?:\.[a-f0-9]{64}){0,3}\z/D', $token)) {
            throw new LocalizedException(__('Review the saved draft in a matching context before continuing.'));
        }
        $db = $this->resource->getConnection();
        $tokens = explode('.', $token);
        $tickets = $db->fetchAll($db->select()->from($this->resource->getTableName('kramkit_label_review'))
            ->where('token IN (?)', $tokens)->where('version = ?', $record['version'])
            ->where('campaign_id = ?', $record['id'])->where('expires_at > ?', gmdate('Y-m-d H:i:s')));
        if (count($tickets) !== count($tokens)) {
            throw new LocalizedException(__('A review expired or changed. Refresh each selected context.'));
        }
        return $tickets;
    }

    public function verify(array $record, string $token): void
    {
        $this->verifyWithProgress($record, $token, null);
    }

    public function verifyWithProgress(array $record, string $token, ?callable $progress): void
    {
        $tickets = $this->tickets($record, $token);
        $draft = $this->validator->normalize($record['draft']);
        $scanned = 0;
        foreach ($tickets as $index => $ticket) {
            [$context, $skus] = json_decode($ticket['context'], true, 64, JSON_THROW_ON_ERROR);
            $context['time'] = max(time(), $context['time']);
            $checkpoint = $progress ? static fn (int $count) => $progress($index, $scanned + $count) : null;
            $check = $this->calculate($draft, $record['id'], $this->context($context), $skus, 0, 0,
                checkpoint: $checkpoint);
            if (!$check['shown'] || !hash_equals($ticket['digest'], $check['digest'])) {
                throw new LocalizedException(__('The matching products or offers changed. Review the campaign again.'));
            }
            $scanned += $check['products'];
            if ($progress) {
                $progress($index + 1, $scanned);
            }
        }
    }

    private function context(array $context): array
    {
        $store = (int)($context['store'] ?? 0);
        $this->access->check([$store]);
        $scope = $this->stores->getStore($store);
        $db = $this->resource->getConnection();
        $group = (int)($context['group'] ?? 0);
        $surface = (string)($context['surface'] ?? 'list');
        if ($store < 1 || !in_array($surface, Validator::SURFACES, true)
            || !$db->fetchOne($db->select()->from($this->resource->getTableName('customer_group'),
                ['customer_group_code'])->where('customer_group_id = ?', $group))
        ) {
            throw new LocalizedException(__('Choose an available store, placement and customer group.'));
        }
        return [
            'store' => $store, 'surface' => $surface, 'group' => $group,
            'time' => (int)($context['time'] ?? time()), 'selection' => $context['selection'] ?? [],
            'currency' => (string)$scope->getCurrentCurrencyCode(), 'preview' => true
        ];
    }

    private function calculate(
        array $draft,
        int $id,
        array $context,
        array $skus,
        int $limit,
        int $offset,
        ?callable $saveBatch = null,
        array $focus = [],
        ?callable $checkpoint = null
    ): ?array {
        $before = $this->publication->active($context['store']);
        $after = array_values(array_filter($before, static fn ($rule) => $rule['id'] !== $id));
        $after[] = ['id' => $id] + $draft;
        $winners = array_column($after, null, 'id');
        $oldPlan = $this->engine->prepare($before);
        $newPlan = $this->engine->prepare($after);
        $result = array_fill_keys(['total','eligible','shown','suppressed','added','removed','replaced','unchanged'], 0);
        $result['rows'] = [];
        $result['reasons'] = [];
        $result['categories'] = [];
        $result['filtered_total'] = 0;
        $variants = [];
        $hash = hash_init('sha256');
        hash_update($hash, $this->canonical([$before, $draft]));
        $db = $this->resource->getConnection();
        $query = $this->catalog($context['store'], $skus);
        $last = 0;
        $scanned = 0;
        do {
            $batch = $db->fetchPairs((clone $query)->where('p.entity_id > ?', $last)->limit(self::BATCH_SIZE));
            if (!$batch) {
                break;
            }
            $last = (int)array_key_last($batch);
            $facts = $this->facts->load(array_keys($batch), $context, array_merge($before, $after));
            $choices = [];
            foreach ($batch as $productId => $sku) {
                $fact = $facts[$productId] ?? ['visible' => false];
                $pick = (int)($fact['selected_id'] ?? 0);
                $choices[] = [$productId, $fact['variants'][$pick]['sku'] ?? $sku, $fact, $pick];
                if (!$skus && empty($context['selection']) && !empty($fact['variants'])) {
                    foreach ($fact['variants'] as $childId => $child) {
                        $variants[$childId] = true;
                        $selected = $fact;
                        $selected['selected_id'] = $childId;
                        $choices[] = [$productId, $child['sku'], $selected, $childId];
                    }
                }
            }
            foreach ($choices as [$productId, $sku, $fact, $childId]) {
                $old = $this->engine->decide($oldPlan, $fact, $context, false)['labels'];
                $new = $this->engine->decide($newPlan, $fact, $context, true, $id);
                $trace = $new['trace'][$id];
                $status = $trace['status'];
                $reason = $trace['reason'];
                $subject = $draft['variant'] !== 'parent' && $childId ? ($fact['variants'][$childId] ?? []) : $fact;
                $prices = null;
                if (!empty($subject['price_visible']) && isset($subject['regular_minor'], $subject['final_minor'])) {
                    $prices = [
                        'currency' => $context['currency'], 'regular' => $subject['regular_minor'] / 100,
                        'final' => $subject['final_minor'] / 100,
                    ];
                }
                if (!$childId && !empty($fact['visible']) && $context['surface'] === 'list') {
                    foreach ($fact['categories'] as $category) {
                        $result['categories'][$category] ??= ['total' => 0, 'shown' => 0];
                        ++$result['categories'][$category]['total'];
                        if ($status === 'shown') {
                            ++$result['categories'][$category]['shown'];
                        }
                    }
                }
                $result['reasons'][$reason] = ($result['reasons'][$reason] ?? 0) + 1;
                if (in_array($status, ['shown', 'suppressed'], true)) {
                    ++$result['eligible'];
                    ++$result[$status];
                }
                // A rolling freshness boundary changes every second even if the public claim is unchanged.
                $stable = static function (array $labels): array {
                    foreach ($labels as &$label) {
                        unset($label['end']);
                        ksort($label);
                    }
                    return $labels;
                };
                $previous = $stable($old);
                $proposed = $stable($new['labels']);
                $change = match (true) {
                    $previous === $proposed => 'unchanged',
                    !$old => 'added',
                    !$new['labels'] => 'removed',
                    default => 'replaced'
                };
                ++$result[$change];
                hash_update($hash, json_encode([$productId, $sku, $childId, $previous, $proposed, $trace, $prices], JSON_THROW_ON_ERROR));
                $matches = !$focus || !array_diff_assoc($focus, ['status' => $status, 'reason' => $reason, 'change' => $change]);
                if ($saveBatch || ($matches && $result['filtered_total'] >= $offset && count($result['rows']) < $limit)) {
                    $image = $subject['thumbnail'] ?? '';
                    if ($image === '' || $image === 'no_selection') {
                        $image = $fact['thumbnail'] ?? '';
                    }
                    $thumbnail = preg_match('~^/(?:[a-z0-9_-]+/)*[a-z0-9._-]+\.(?:webp|png|jpe?g|gif)$~iD', $image)
                        ? rtrim($fact['media_url'], '/') . '/catalog/product' . $image : '';
                    $result['rows'][] = [
                        'prices' => $prices, 'thumbnail' => $thumbnail,
                        'id' => (int)$productId, 'sku' => $sku, 'selected' => $childId,
                        'name' => (string)($fact['variants'][$childId]['name'] ?? $fact['name'] ?? ''),
                        'before_labels' => $old, 'after_labels' => $new['labels'],
                        'winner_name' => $winners[$trace['winner'] ?? -1]['name'] ?? '',
                        'winner_priority' => $winners[$trace['winner'] ?? -1]['priority'] ?? null,
                        'before' => implode(' · ', array_column($old, 'text')),
                        'after' => implode(' · ', array_column($new['labels'], 'text')),
                        'status' => $status, 'reason' => $reason, 'winner' => $trace['winner'] ?? null,
                        'change' => $change
                    ];
                }
                $result['filtered_total'] += (int) $matches;
                ++$result['total'];
            }
            $scanned += count($batch);
            if ($checkpoint) {
                $checkpoint($scanned);
            }
            if ($saveBatch) {
                if (!$saveBatch($scanned, $result['total'] - count($result['rows']), $result['rows'])) {
                    return null;
                }
                $result['rows'] = [];
            }
        } while (count($batch) === self::BATCH_SIZE);
        $result['products'] = $scanned;
        $result['variants'] = count($variants);
        $result['digest'] = hash_final($hash);
        $result['truncated'] = $result['filtered_total'] > $offset + count($result['rows']);
        return $result;
    }

    private function catalog(int $store, array $skus): Select
    {
        $db = $this->resource->getConnection();
        $website = (int)$this->stores->getStore($store)->getWebsiteId();
        $query = $db->select()->from(['p' => $this->resource->getTableName('catalog_product_entity')], ['entity_id','sku'])
            ->joinInner(['pw' => $this->resource->getTableName('catalog_product_website')],
                'pw.product_id = p.entity_id', [])->where('pw.website_id = ?', $website)->order('p.entity_id');
        if ($skus) {
            $query->where('p.sku IN (?)', array_values($skus));
        }
        return $query;
    }

    private function canonical(array $value): string
    {
        if (!array_is_list($value)) {
            ksort($value);
        }
        foreach ($value as $key => $child) {
            if (is_array($child)) {
                if (in_array($key, ['surfaces', 'stores', 'groups', 'skus', 'exclude', 'categories'], true)) {
                    sort($child);
                }
                $value[$key] = $this->canonical($child);
            }
        }
        return json_encode($value, JSON_THROW_ON_ERROR);
    }
}
