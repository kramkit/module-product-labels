<?php
declare(strict_types=1);

namespace KramKit\ProductLabels\Model\Decision;

class SignalMetrics
{
    public const RECIPES = ['bestseller', 'trending', 'top_rated'];
    public const ORDER_RECIPES = ['bestseller', 'trending'];
    public const RATING_MINIMUM = 8000;
    public const DAY = 86400;
    public const WINDOWS = ['7', '14', '30'];

    public static function window(array $campaign): int
    {
        $window = $campaign['signal_window'] ?? 'default';
        return in_array($window, self::WINDOWS, true) ? (int)$window
            : (($campaign['recipe'] ?? '') === 'trending' ? 7 : 30);
    }

    /** Convert four-place Magento sales quantities to integer units before calculating ranks. */
    public function retainedUnits(array $line): int
    {
        $ordered = $this->units($line['qty_ordered'] ?? null);
        $canceled = $this->units($line['qty_canceled'] ?? null);
        $invoiced = $this->units($line['qty_invoiced'] ?? null);
        $refunded = $this->units($line['qty_refunded'] ?? null);
        return max(0, min(max(0, $ordered - $canceled), $invoiced) - $refunded);
    }

    /**
     * Merchandise is counted once per product per order, with positive quantities from repeated lines.
     */
    public function sales(array $orders, array $items, int $asOf): array
    {
        $recent = $asOf - 7 * self::DAY;
        $previous = $asOf - 14 * self::DAY;
        $seen = [];
        $products = [];
        foreach ($items as $line) {
            $id = (int)$line['product_id'];
            $orderId = (int)$line['order_id'];
            $placed = $orders[$orderId] ?? 0;
            $quantity = $this->retainedUnits($line);
            if (!$id || !$quantity || $placed < $asOf - 30 * self::DAY || $placed >= $asOf) {
                continue;
            }
            $products[$id] ??= ['month' => 0, 'month_orders' => 0, 'recent' => 0, 'recent_orders' => 0, 'previous' => 0];
            $first = !isset($seen[$id][$orderId]);
            $seen[$id][$orderId] = true;
            $products[$id]['month'] += $quantity;
            $products[$id]['month_orders'] += (int)$first;
            if ($placed >= $recent) {
                $products[$id]['recent'] += $quantity;
                $products[$id]['recent_orders'] += (int)$first;
            } elseif ($placed >= $previous) {
                $products[$id]['previous'] += $quantity;
            }
        }
        return $products;
    }

    /** Every product tied at the largest score keeps its first place; IDs do not determine rank. */
    public function categoryWinners(array $products, iterable $memberships): array
    {
        $categories = [];
        foreach ($memberships as $row) {
            $category = (int)$row['category_id'];
            $id = (int)$row['product_id'];
            $product = $products[$id] ?? null;
            if (!$product) {
                continue;
            }
            $this->rank($categories, $category, 'bestseller', $id, $product['month'], $product['month_orders']);
            // A new product without a baseline has insufficient evidence for a growth claim.
            if ($product['previous'] > 0 && $product['recent'] > $product['previous']) {
                $this->rank(
                    $categories,
                    $category,
                    'trending',
                    $id,
                    $product['recent'] - $product['previous'],
                    $product['recent_orders']
                );
            }
        }
        $winners = [];
        foreach ($categories as $category => $rank) {
            foreach ($rank as $recipe => $top) {
                foreach ($top['observations'] as $id => $observations) {
                    $winners[$id][$recipe][$category] = $observations;
                }
            }
        }
        return $winners;
    }

    /** Aggregate all supported windows from one bounded order read. */
    public function salesWindows(array $orders, array $items, int $asOf): array
    {
        $products = [];
        $seen = [];
        foreach ($items as $line) {
            $id = (int)$line['product_id'];
            $order = (int)$line['order_id'];
            $placed = $orders[$order] ?? 0;
            $units = $this->retainedUnits($line);
            if (!$id || !$units || $placed >= $asOf || $placed < $asOf - 60 * self::DAY) {
                continue;
            }
            foreach (self::WINDOWS as $window) {
                $days = (int)$window;
                if ($placed >= $asOf - $days * self::DAY) {
                    $products[$id][$window]['recent'] = ($products[$id][$window]['recent'] ?? 0) + $units;
                    if (!isset($seen[$id][$window][$order])) {
                        $products[$id][$window]['orders'] = ($products[$id][$window]['orders'] ?? 0) + 1;
                        $seen[$id][$window][$order] = true;
                    }
                } elseif ($placed >= $asOf - 2 * $days * self::DAY) {
                    $products[$id][$window]['previous'] = ($products[$id][$window]['previous'] ?? 0) + $units;
                }
            }
        }
        return $products;
    }

    public function categoryWindowWinners(array $products, iterable $memberships): array
    {
        $categories = [];
        foreach ($memberships as $row) {
            $category = (int)$row['category_id'];
            $id = (int)$row['product_id'];
            foreach ($products[$id] ?? [] as $window => $values) {
                $recent = $values['recent'] ?? 0;
                $previous = $values['previous'] ?? 0;
                if ($recent > 0) {
                    $this->rank($categories, $category, 'bestseller_' . $window, $id, $recent, $values['orders']);
                }
                if ($previous > 0 && $recent > $previous) {
                    $this->rank($categories, $category, 'trending_' . $window, $id, $recent - $previous, $values['orders']);
                }
            }
        }
        $winners = [];
        foreach ($categories as $category => $rank) {
            foreach ($rank as $key => $top) {
                [$recipe, $window] = explode('_', $key);
                foreach ($top['observations'] as $id => $orders) {
                    $winners[$id]['signal_windows'][$recipe][$window][$category] = [
                        'orders' => $orders, 'units' => $products[$id][$window]['recent'],
                    ];
                }
            }
        }
        return $winners;
    }

    /** One approved product review counts once, regardless of its number of rating dimensions. */
    public function ratings(array $reviews, array $votes): array
    {
        $dimensions = [];
        foreach ($votes as $vote) {
            $review = (int)$vote['review_id'];
            $dimension = (int)$vote['rating_id'];
            $percent = (int)$vote['percent'];
            if (isset($reviews[$review]) && $dimension > 0 && $percent > 0 && $percent <= 100) {
                $dimensions[$review][$dimension] = min($dimensions[$review][$dimension] ?? 100, $percent);
            }
        }
        $ratings = [];
        foreach ($dimensions as $review => $values) {
            $id = $reviews[$review];
            $ratings[$id] ??= ['sum' => 0, 'reviews' => 0];
            $ratings[$id]['sum'] += intdiv(array_sum($values) * 100, count($values));
            ++$ratings[$id]['reviews'];
        }

        $result = [];
        foreach ($ratings as $id => $rating) {
            $score = intdiv($rating['sum'], $rating['reviews']);
            if ($score >= self::RATING_MINIMUM) {
                $result[$id]['top_rated'] = $rating['reviews'];
            }
        }
        return $result;
    }

    private function rank(array &$categories, int $category, string $recipe, int $product, int $score, int $observations): void
    {
        $top = $categories[$category][$recipe]['score'] ?? 0;
        if ($score > $top) {
            $categories[$category][$recipe] = ['score' => $score, 'observations' => [$product => $observations]];
        } elseif ($score === $top) {
            $categories[$category][$recipe]['observations'][$product] = $observations;
        }
    }

    private function units(mixed $quantity): int
    {
        return is_numeric($quantity) && is_finite((float)$quantity)
            ? max(0, (int)round((float)$quantity * 10000)) : 0;
    }
}
