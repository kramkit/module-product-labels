<?php
declare(strict_types=1);

namespace KramKit\ProductLabels\Model;

use KramKit\ProductLabels\Model\Decision\Conditions;
use KramKit\ProductLabels\Model\Decision\SignalMetrics;

class Engine
{
    private const PRICE_RECIPES = ['sale', 'amount', 'ending'];
    private const PURCHASE_RECIPES = ['sale', 'amount', 'ending', 'low_stock', 'back_in_stock', 'exclusive'];
    public const QUOTE_SURFACES = ['cart', 'minicart', 'checkout'];

    public function __construct(private readonly Conditions $conditions)
    {
    }

    public function evaluate(array $campaigns, array $fact, array $context): array
    {
        return $this->decide($this->prepare($campaigns), $fact, $context);
    }

    /** Sort and compile lookup sets once for a page, comparison or worker scan. */
    public function prepare(array $campaigns): array
    {
        usort($campaigns, static fn (array $a, array $b): int =>
            [$a['priority'], $a['id'] ?? 0] <=> [$b['priority'], $b['id'] ?? 0]);

        $global = $bySku = $byCategory = $positions = [];
        $narrow = count($campaigns) >= 8;
        $entries = 0;
        foreach ($campaigns as $index => &$rule) {
            $rule['_dependencies'] = $this->conditions->dependencies([$rule]);
            $rule['_skus'] = array_fill_keys($rule['skus'], true);
            $rule['_exclude'] = array_fill_keys($rule['exclude'], true);
            $positions[$rule['id'] ?? 0] = $index;
            if (!$narrow || $rule['all_products'] || $entries >= 100000) {
                $global[$index] = $rule;
                continue;
            }
            foreach ($rule['skus'] as $sku) {
                $bySku[$sku][$index] = $rule;
                ++$entries;
            }
            foreach ($rule['categories'] as $category) {
                $byCategory[$category][$index] = $rule;
                ++$entries;
            }
        }
        return compact('campaigns', 'global', 'bySku', 'byCategory', 'positions');
    }

    /** A comparison needs the draft's explanation even for an explicit target miss. */
    public function decide(
        array $plan,
        array $fact,
        array $context,
        bool $explain = true,
        ?int $focus = null
    ): array {
        $campaigns = $plan['campaigns'];
        if ((!$explain || $focus !== null) && empty($fact['variants'])
            && (count($plan['global']) < count($campaigns))
        ) {
            $campaigns = $plan['global'] + ($plan['bySku'][$fact['sku'] ?? ''] ?? []);
            foreach ($fact['categories'] ?? [] as $category) {
                $campaigns += $plan['byCategory'][$category] ?? [];
            }
            if ($focus !== null && isset($plan['positions'][$focus])) {
                $index = $plan['positions'][$focus];
                $campaigns[$index] = $plan['campaigns'][$index];
            }
            ksort($campaigns, SORT_NUMERIC);
        }
        $labels = $trace = $messages = $families = $slots = [];
        $limit = ($context['surface'] ?? '') === 'product' ? 2 : 1;
        $first = null;
        foreach ($campaigns as $campaign) {
            $id = (int)($campaign['id'] ?? 0);
            $record = $explain && ($focus === null || $focus === $id);
            if (!$record && count($labels) >= $limit) {
                if ($focus === null || isset($trace[$focus])) {
                    break;
                }
                continue;
            }
            [$label, $reason] = $this->candidate($campaign, $fact, $context);
            if ($label === null) {
                if ($record) {
                    $trace[$id] = $this->decision('excluded', $reason);
                }
                continue;
            }
            $message = mb_strtolower((string)preg_replace('/\s+/u', ' ', trim($label['text'])));
            $family = $label['family'];
            $slot = $label['position'];
            [$reason, $winner] = match (true) {
                isset($messages[$message]) => ['duplicate', $messages[$message]],
                isset($families[$family]) => ['family', $families[$family]],
                isset($slots[$slot]) => ['placement', $slots[$slot]],
                count($labels) >= $limit => ['surface_limit', $first],
                default => [null, null],
            };
            if ($reason !== null) {
                if ($record) {
                    $trace[$id] = $this->decision('suppressed', $reason, $winner);
                }
                continue;
            }

            $first ??= $id;
            $labels[] = $label;
            $messages[$message] = $families[$family] = $slots[$slot] = $id;
            if ($record) {
                $trace[$id] = $this->decision('shown', 'matched');
            } elseif (!$explain && count($labels) >= $limit) {
                break;
            }
        }
        return ['labels' => $labels, 'trace' => $trace];
    }

    private function candidate(array $campaign, array $parent, array $context): array
    {
        $time = (int)($context['time'] ?? time());
        $store = (int)($context['store'] ?? 0);
        $group = (int)($context['group'] ?? 0);
        $surface = $context['surface'] ?? '';
        $scope = match (true) {
            ($parent['visible'] ?? false) !== true => 'product_unavailable',
            !empty($parent['invalid_selection']) => 'invalid_selection',
            !in_array($store, $campaign['stores'], true) => 'store',
            $campaign['groups'] && !in_array($group, $campaign['groups'], true) => 'audience',
            !in_array($surface, $campaign['surfaces'], true) => 'surface',
            $campaign['start'] > $time => 'before_start',
            $campaign['end'] > 0 && $campaign['end'] <= $time => 'ended',
            default => null,
        };
        if ($scope !== null) {
            return [null, $scope];
        }

        $selected = $parent['variants'][$parent['selected_id'] ?? 0] ?? null;
        if ($campaign['variant'] === 'selected' && $selected === null && $parent['type'] === 'configurable') {
            return [null, 'selection_required'];
        }
        $fact = $campaign['variant'] === 'parent' || $selected === null ? $parent : $selected;
        $exclude = $campaign['_exclude'];
        if (isset($exclude[$parent['sku']]) || ($selected && isset($exclude[$selected['sku']]))) {
            return [null, 'excluded_sku'];
        }
        // A parent-only message must not imply that a specifically excluded option is included.
        if ($exclude && $selected === null) {
            foreach ($parent['variants'] ?? [] as $variant) {
                if (isset($exclude[$variant['sku']])) {
                    return [null, 'excluded_sku'];
                }
            }
        }
        $categories = $fact['categories'] === $parent['categories']
            ? $parent['categories'] : array_merge($parent['categories'], $fact['categories']);
        if (!$this->targets($campaign, $parent['sku'], $fact['sku'], $categories, $fact['variants'] ?? [])) {
            return [null, 'product_target'];
        }
        if ($campaign['recipe'] === 'spotlight' && !$this->intersects($categories, $campaign['categories'])) {
            return [null, 'product_target'];
        }

        $dependencies = $campaign['_dependencies'];
        if ($dependencies['stock'] && in_array($surface, self::QUOTE_SURFACES, true)) {
            return [null, 'quote_context_required'];
        }
        if ($campaign['conditions']) {
            $inputs = ['category' => array_values(array_unique($categories))] + $fact['conditions'];
            if ($campaign['variant'] !== 'parent') {
                $inputs['sku'] = array_values(array_unique([$parent['sku'], $fact['sku']]));
            }
            $condition = $this->conditions->matches($campaign['conditions'], $inputs);
            if ($condition !== true) {
                return [null, $condition === null ? 'condition_unknown' : 'condition_failed'];
            }
        }

        [$reason, $evidenceEnd] = $this->evidence($campaign, $fact, $time, !empty($context['preview']));
        if ($reason !== null) {
            return [null, $reason];
        }

        $copy = $campaign['translations'][$store] ?? [];
        $tokens = ['{sku}' => $fact['sku'], '{name}' => $fact['name']];
        if (isset($fact['percent'])) {
            $tokens['{percent}'] = (string)$fact['percent'];
        }
        if (!empty($fact['formatted_amount'])) {
            $tokens['{amount}'] = $fact['formatted_amount'];
        }
        if (!empty($campaign['end']) && !empty($fact['store_timezone'])) {
            try {
                $tokens['{end_date}'] = (new \DateTimeImmutable('@' . $campaign['end']))
                    ->setTimezone(new \DateTimeZone($fact['store_timezone']))->format('Y-m-d');
            } catch (\Exception $exception) {
                // A missing or invalid store timezone cannot support a date claim.
            }
        }
        if (in_array($campaign['recipe'], SignalMetrics::ORDER_RECIPES, true)) {
            $window = SignalMetrics::window($campaign);
            $values = $fact['signals']['signal_windows'][$campaign['recipe']][$window][$campaign['categories'][0] ?? 0] ?? null;
            $tokens['{period_days}'] = (string)$window;
            if (is_array($values) && isset($values['units']) && is_int($values['units']) && $values['units'] > 0) {
                $tokens['{sales_count}'] = rtrim(rtrim(number_format($values['units'] / 10000, 4, '.', ''), '0'), '.');
            }
        }
        $label = [];
        foreach (['text', 'short_text', 'detail'] as $key) {
            $raw = ($copy[$key] ?? '') !== '' ? $copy[$key] : $campaign[$key];
            if (strpbrk(str_replace(array_keys($tokens), '', $raw), '{}') !== false) {
                return [null, 'variable_unknown'];
            }
            $label[$key] = strtr($raw, $tokens);
        }
        if ($label['text'] === '') {
            return [null, 'copy_missing'];
        }
        $label['url'] = Validator::safeLink($campaign['url']) ? $campaign['url'] : '';
        $label['image'] = '';
        if (preg_match(Validator::ASSET_PATTERN, $campaign['image']) && !empty($fact['media_url'])) {
            $label['image'] = rtrim($fact['media_url'], '/') . '/' . $campaign['image'];
        }
        $end = $this->earliest($campaign['end'], $evidenceEnd);
        if (empty($context['preview'])) {
            if ($dependencies['price']) {
                $end = $this->earliest($end, $fact['price_until'] ?? 0);
            }
            if ($dependencies['stock']) {
                $end = $this->earliest($end, $fact['stock_until'] ?? 0);
            }
        }
        $design = $campaign['overrides'][$surface] ?? [];
        $design += array_intersect_key($campaign, array_flip(Validator::DESIGN));
        $design += ['scale' => 100, 'border' => -1, 'radius' => -1, 'inset' => 4];
        return [$label + $design + [
            'family' => $campaign['family'],
            'end' => $end,
        ], 'matched'];
    }

    private function targets(array $campaign, string $parent, string $sku, array $categories, array $variants): bool
    {
        if ($campaign['all_products'] || isset($campaign['_skus'][$parent]) || isset($campaign['_skus'][$sku])
            || $this->intersects($categories, $campaign['categories'])
        ) {
            return true;
        }
        if (!$variants) {
            return false;
        }
        foreach ($variants as $variant) {
            if (!isset($campaign['_skus'][$variant['sku']])
                && !$this->intersects($variant['categories'], $campaign['categories'])
            ) {
                return false;
            }
        }
        return true;
    }

    private function evidence(array $campaign, array $fact, int $time, bool $preview): array
    {
        $recipe = $campaign['recipe'];
        $isSavings = in_array($recipe, self::PRICE_RECIPES, true);
        $isPurchase = in_array($recipe, self::PURCHASE_RECIPES, true)
            || ($recipe !== 'sold_out' && $campaign['family'] === 'offer');
        if ($isSavings && !($fact['price_visible'] ?? false)) {
            return ['price_hidden', 0];
        }
        if ($isPurchase && !($fact['can_buy'] ?? false)) {
            return ['purchase_blocked', 0];
        }
        if (in_array($recipe, SignalMetrics::RECIPES, true)) {
            return $this->signalEvidence($campaign, $fact, $time, $preview);
        }

        if ($isSavings) {
            if (($fact['purchasable'] ?? null) !== true) {
                return [isset($fact['purchasable']) ? 'out_of_stock' : 'stock_unknown', 0];
            }
            $value = $recipe === 'amount'
                ? (isset($fact['amount_minor']) ? $fact['amount_minor'] / 100 : null)
                : ($fact['percent'] ?? null);
            if ($value === null) {
                return ['price_unknown', 0];
            }
            if ($value <= 0 || (isset($fact['percent']) && $fact['percent'] < 1)) {
                return ['no_savings', 0];
            }
            if ($value < $campaign['minimum']) {
                return ['minimum', 0];
            }
            $offerEnd = $fact['offer_end'] ?? 0;
            if ($recipe === 'ending') {
                if ($offerEnd <= $time) {
                    return ['offer_end_unknown', 0];
                }
                if ($this->earliest($offerEnd, $campaign['end']) - $time > $campaign['threshold'] * 3600) {
                    return ['ending_threshold', 0];
                }
            }
            return [null, $offerEnd];
        }

        return match ($recipe) {
            'new' => $this->newEvidence($fact, $time),
            'low_stock' => $this->stockEvidence($fact, $campaign['threshold']),
            'sold_out' => match ($fact['salable'] ?? null) {
                false => [null, 0],
                true => ['in_stock', 0],
                default => ['stock_unknown', 0],
            },
            'back_in_stock' => $this->restockEvidence($fact, $time, $campaign['threshold']),
            'exclusive' => ($campaign['confirmed'] ?? false) ? [null, 0] : ['confirmation_required', 0],
            default => [null, 0],
        };
    }

    private function signalEvidence(array $campaign, array $fact, int $time, bool $preview): array
    {
        $signals = $fact['signals'] ?? [];
        $recipe = $campaign['recipe'];
        $rating = $recipe === 'top_rated';
        $end = $signals['signal_until'] ?? 0;
        if (empty($signals[$rating ? 'ratings_ready' : 'sales_ready']) || !$end || (!$preview && $end <= $time)) {
            return ['signal_unavailable', 0];
        }
        if ($rating) {
            $sample = $signals[$recipe] ?? 0;
        } else {
            $category = $campaign['categories'][0] ?? 0;
            if (!in_array($category, $fact['categories'], true)) {
                return ['product_target', 0];
            }
            $window = SignalMetrics::window($campaign);
            $value = $signals['signal_windows'][$recipe][$window][$category] ?? null;
            if (is_array($value)) {
                $sample = $value['orders'] ?? 0;
            } elseif (!isset($signals['signal_windows']) && $window === ($recipe === 'bestseller' ? 30 : 7)) {
                // Snapshots created before selectable windows remain usable until expiry.
                $sample = $signals[$recipe][$category] ?? 0;
            } else {
                $sample = 0;
            }
        }
        if (!$sample) {
            return ['signal_not_qualified', 0];
        }
        if ($sample < $campaign['threshold']) {
            return ['signal_sample', 0];
        }
        return [null, $preview ? 0 : $end];
    }

    private function newEvidence(array $fact, int $time): array
    {
        $from = $fact['new_from'] ?? 0;
        $to = $fact['new_to'] ?? 0;
        return ($from || $to) && (!$from || $from <= $time) && (!$to || $to > $time)
            ? [null, $to] : ['new_dates', 0];
    }

    private function stockEvidence(array $fact, float $limit): array
    {
        if (!isset($fact['salable'], $fact['stock_qty'])) {
            return ['stock_unknown', 0];
        }
        return $fact['salable'] && $fact['stock_qty'] > 0 && $fact['stock_qty'] <= $limit
            ? [null, 0] : ['stock_threshold', 0];
    }

    private function restockEvidence(array $fact, int $time, float $days): array
    {
        if (($fact['purchasable'] ?? null) !== true) {
            return [isset($fact['purchasable']) ? 'out_of_stock' : 'stock_unknown', 0];
        }
        $start = $fact['restocked_at'] ?? 0;
        $end = (int)($start + $days * 86400);
        return $start > 0 && $start <= $time && $end > $time
            ? [null, $end] : ['restock_missing', 0];
    }

    private function decision(string $status, string $reason, ?int $winner = null): array
    {
        return ['status' => $status, 'reason' => $reason, 'winner' => $winner];
    }

    private function earliest(int $first, int $second): int
    {
        return $first && $second ? min($first, $second) : ($first ?: $second);
    }

    private function intersects(array $source, array $target): bool
    {
        foreach ($source as $value) {
            if (in_array($value, $target, true)) {
                return true;
            }
        }
        return false;
    }
}
