<?php

declare(strict_types=1);

namespace KramKit\ProductLabels\Model\Storefront;

use InvalidArgumentException;
use KramKit\ProductLabels\Model\Resolver;

class Batch
{
    public const LIMIT = 120;
    public const QUOTE_SURFACES = ['cart', 'minicart', 'checkout'];

    private const SURFACES = [
        'list', 'product', 'widget', 'related', 'upsell', 'crosssell', 'wishlist', 'compare'
    ];

    public function __construct(private readonly Resolver $resolver)
    {
    }

    /**
     * Preserve request order. A product may appear with several different selections in one batch.
     */
    public function resolve(
        array $requests,
        array $context,
        bool $withTransition,
        ?array $quoteItems = null
    ): array {
        if (!array_is_list($requests) || count($requests) > self::LIMIT) {
            throw new InvalidArgumentException('Expected a list of at most ' . self::LIMIT . ' requests.');
        }

        $rows = [];
        $batches = [];
        foreach ($requests as $index => $request) {
            if (!is_array($request)) {
                throw new InvalidArgumentException('Invalid product label request.');
            }
            $item = null;
            $surface = $request['surface'] ?? null;
            if ($quoteItems !== null && in_array($surface, self::QUOTE_SURFACES, true)) {
                $item = $request['item'] ?? null;
                if (array_diff(array_keys($request), ['item', 'surface']) || !is_int($item)
                    || $item < 1 || $item > 2147483647
                ) {
                    throw new InvalidArgumentException('Invalid quote item request.');
                }
                if (!isset($quoteItems[$item])) {
                    $rows[$index] = ['item' => $item, 'surface' => $surface, 'labels' => []];
                    continue;
                }
                $request = $quoteItems[$item];
            } elseif (array_diff(array_keys($request), ['product', 'selected', 'surface'])) {
                throw new InvalidArgumentException('Invalid product label request.');
            }

            $product = $request['product'] ?? null;
            $selected = $request['selected'] ?? 0;
            if (!is_int($product) || $product < 1 || $product > 2147483647
                || !is_int($selected) || $selected < 0 || $selected > 2147483647 || $selected === $product
                || ($item === null && !in_array($surface, self::SURFACES, true))
            ) {
                throw new InvalidArgumentException('Invalid product, selection or catalog surface.');
            }

            $rows[$index] = $item === null
                ? ['product' => $product, 'selected' => $selected ?: null, 'surface' => $surface, 'labels' => []]
                : ['item' => $item, 'surface' => $surface, 'labels' => []];

            $batches[$surface][$product][$selected][] = $index;
        }

        [$placements, $transition] = $this->resolver->placements($batches, $context, $withTransition);
        foreach ($placements as $index => $labels) {
            $rows[$index]['labels'] = $labels;
        }
        return ['rows' => $rows, 'time' => $context['time'], 'transition' => $transition];
    }
}
