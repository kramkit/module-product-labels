<?php
declare(strict_types=1);

namespace KramKit\ProductLabels\Model\Decision;

use KramKit\ProductLabels\Model\Validator;
use Magento\Framework\Exception\LocalizedException;

class Conditions
{
    private const FIELDS = [
        'sku' => 'string', 'type' => 'string', 'attribute_set' => 'integer', 'category' => 'integer',
        'regular_price' => 'number', 'final_price' => 'number', 'discount_percent' => 'number',
        'discount_amount' => 'number', 'stock_status' => 'stock', 'stock_qty' => 'number',
    ];
    private const GROUPS = ['all', 'any', 'none'];
    private const OPS = ['eq', 'neq', 'in', 'not_in', 'gt', 'gte', 'lt', 'lte', 'contains', 'exists', 'missing'];
    private const PRICE_FIELDS = ['regular_price', 'final_price', 'discount_percent', 'discount_amount'];
    private const STOCK_FIELDS = ['stock_status', 'stock_qty'];

    public function normalize(mixed $value): array
    {
        if ($value === []) {
            return [];
        }
        $nodes = 0;
        return $this->node($value, 1, $nodes);
    }

    public function attributeCodes(array $campaigns): array
    {
        $codes = [];
        foreach ($campaigns as $campaign) {
            foreach ($this->fields($campaign['conditions'] ?? []) as $field) {
                if (str_starts_with($field, 'attribute:')) {
                    $codes[substr($field, 10)] = true;
                }
            }
        }
        return array_keys($codes);
    }

    public function usesOnlyCatalogFields(array $conditions): bool
    {
        return !array_diff($this->fields($conditions), ['sku', 'type', 'attribute_set', 'category']);
    }

    public function dependencies(array $campaigns): array
    {
        $price = $stock = $restock = $quantity = false;
        foreach ($campaigns as $campaign) {
            $fields = $this->fields($campaign['conditions'] ?? []);
            $recipe = $campaign['recipe'];
            $price = $price || in_array($recipe, ['sale', 'amount', 'ending'], true)
                || (bool)array_intersect($fields, self::PRICE_FIELDS);
            $stock = $stock || in_array($recipe, ['low_stock', 'sold_out', 'back_in_stock'], true)
                || (bool)array_intersect($fields, self::STOCK_FIELDS);
            $restock = $restock || $recipe === 'back_in_stock';
            $quantity = $quantity || $recipe === 'low_stock' || in_array('stock_qty', $fields, true);
        }
        return ['price' => $price, 'stock' => $stock || $price, 'restock' => $restock, 'quantity' => $quantity];
    }

    /** Null means a required fact could not be verified, including through negation. */
    public function matches(array $node, array $facts): ?bool
    {
        if (!$node) {
            return true;
        }
        foreach (self::GROUPS as $operator) {
            if (isset($node[$operator])) {
                $unknown = false;
                foreach ($node[$operator] as $child) {
                    $result = $this->matches($child, $facts);
                    if ($operator === 'all' && $result === false) {
                        return false;
                    }
                    if ($operator !== 'all' && $result === true) {
                        return $operator === 'any';
                    }
                    $unknown = $unknown || $result === null;
                }
                return $unknown ? null : $operator !== 'any';
            }
        }

        $field = $node['field'];
        if (!array_key_exists($field, $facts)) {
            return null;
        }
        $fact = $facts[$field];
        if ($node['op'] === 'exists') {
            return $fact !== null;
        }
        if ($node['op'] === 'missing') {
            return $fact === null;
        }
        if ($fact === null) {
            return null;
        }
        $expected = $node['value'];
        $values = is_array($fact) ? $fact : [$fact];
        return match ($node['op']) {
            'eq', 'neq', 'in', 'not_in' => $this->equality(
                $values,
                in_array($node['op'], ['eq', 'neq'], true) ? [$expected] : $expected,
                in_array($node['op'], ['neq', 'not_in'], true)
            ),
            'contains' => $this->contains($values, $expected),
            'gt', 'gte', 'lt', 'lte' => $this->compare($values, $expected, $node['op']),
            default => null,
        };
    }

    private function node(mixed $node, int $depth, int &$count): array
    {
        if (!is_array($node) || $depth > 6 || ++$count > 100) {
            throw new LocalizedException(__('Conditions are limited to 100 rules and six nesting levels.'));
        }
        foreach (self::GROUPS as $group) {
            if (array_key_exists($group, $node)) {
                if (count($node) !== 1 || !$node[$group]) {
                    throw new LocalizedException(__('Each condition group needs one operator and at least one child.'));
                }
                $children = Validator::listValues($node[$group], $group, 100);
                $clean = [];
                foreach ($children as $child) {
                    $clean[] = $this->node($child, $depth + 1, $count);
                }
                return [$group => $clean];
            }
        }
        if (!isset($node['field'], $node['op']) || array_diff(array_keys($node), ['field', 'op', 'value'])
            || !is_string($node['field'])
        ) {
            throw new LocalizedException(__('Each condition needs an allowed field and operator.'));
        }
        $field = $node['field'];
        $kind = self::FIELDS[$field] ?? null;
        if ($kind === null && preg_match('/\Aattribute:[a-z][a-z0-9_]{0,29}\z/D', $field)) {
            $kind = 'attribute';
        }
        if ($kind === null) {
            throw new LocalizedException(__('Condition field %1 is unavailable.', $field));
        }
        $op = Validator::choice($node['op'], 'operator', self::OPS);
        $clean = ['field' => $field, 'op' => $op];
        if (in_array($op, ['exists', 'missing'], true)) {
            if (isset($node['value'])) {
                throw new LocalizedException(__('Presence conditions do not accept a value.'));
            }
            return $clean;
        }
        if (!isset($node['value'])) {
            throw new LocalizedException(__('Condition %1 requires a value.', $field));
        }
        if (in_array($op, ['gt', 'gte', 'lt', 'lte'], true) && !in_array($kind, ['number', 'integer', 'attribute'], true)) {
            throw new LocalizedException(__('Condition %1 does not support numeric comparisons.', $field));
        }
        if ($op === 'contains' && !in_array($kind, ['string', 'attribute'], true)) {
            throw new LocalizedException(__('Condition %1 does not support text matching.', $field));
        }
        if (in_array($op, ['in', 'not_in'], true)) {
            $values = Validator::listValues($node['value'], 'condition values', 100);
            if (!$values) {
                throw new LocalizedException(__('List conditions require at least one value.'));
            }
            $clean['value'] = array_map(fn ($value) => $this->scalar($value, $kind, $op), $values);
            return $clean;
        }
        return $clean + ['value' => $this->scalar($node['value'], $kind, $op)];
    }

    private function scalar(mixed $value, string $kind, string $op): string|int|float|bool
    {
        return match ($kind) {
            'integer' => Validator::integer($value, 'condition value', 1, 2147483647),
            'number' => Validator::number($value, 'condition value', 0, 100000000),
            'stock' => Validator::choice($value, 'stock status', ['in_stock', 'out_of_stock']),
            'attribute' => match (true) {
                $op === 'contains' => Validator::plain($value, 'condition value', 200, true),
                in_array($op, ['gt', 'gte', 'lt', 'lte'], true) || is_int($value) || is_float($value)
                    => Validator::number($value, 'condition value', -100000000, 100000000),
                is_bool($value) => $value,
                default => Validator::plain($value, 'condition value', 200, true),
            },
            default => Validator::plain($value, 'condition value', 200, true),
        };
    }

    private function fields(array $node): array
    {
        if (!$node) {
            return [];
        }
        if (isset($node['field'])) {
            return [$node['field']];
        }
        $fields = [];
        foreach (reset($node) as $child) {
            array_push($fields, ...$this->fields($child));
        }
        return $fields;
    }

    private function equality(array $facts, array $values, bool $negate): ?bool
    {
        $known = !$facts;
        foreach ($facts as $fact) {
            foreach ($values as $value) {
                $known = $known || gettype($fact) === gettype($value)
                    || ($this->numeric($fact) && $this->numeric($value));
                if ($fact === $value || (($this->numeric($fact) && $this->numeric($value)) && $fact == $value)) {
                    return !$negate;
                }
            }
        }
        return $known ? $negate : null;
    }

    private function contains(array $facts, string $value): ?bool
    {
        $known = false;
        foreach ($facts as $fact) {
            if (is_string($fact)) {
                $known = true;
                if (mb_stripos($fact, $value) !== false) {
                    return true;
                }
            }
        }
        return $known ? false : null;
    }

    private function compare(array $facts, mixed $value, string $op): ?bool
    {
        $known = false;
        foreach ($facts as $fact) {
            if (!$this->numeric($fact) || !$this->numeric($value)) {
                continue;
            }
            $known = true;
            $match = match ($op) {
                'gt' => $fact > $value,
                'gte' => $fact >= $value,
                'lt' => $fact < $value,
                'lte' => $fact <= $value,
            };
            if ($match) {
                return true;
            }
        }
        return $known ? false : null;
    }

    private function numeric(mixed $value): bool
    {
        return is_int($value) || is_float($value);
    }
}
