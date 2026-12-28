<?php
declare(strict_types=1);

namespace KramKit\ProductLabels\Model;

use KramKit\ProductLabels\Model\Decision\AttributeCatalog;
use KramKit\ProductLabels\Model\Decision\Conditions;
use KramKit\ProductLabels\Model\Decision\SignalMetrics;
use Magento\Framework\Exception\LocalizedException;

class Validator
{
    public const RECIPES = [
        'sale', 'amount', 'new', 'manual', 'low_stock', 'sold_out', 'back_in_stock',
        'attribute', 'ending', 'collection', 'spotlight', 'exclusive', 'bestseller', 'trending', 'top_rated',
    ];
    public const STYLES = ['pill', 'rectangle', 'outline', 'ribbon', 'round', 'compact'];
    public const POSITIONS = ['price', 'name', 'above', 'below', 'top-start', 'top-end', 'bottom-start', 'bottom-end'];
    public const SURFACES = [
        'list', 'product', 'widget', 'related', 'upsell', 'crosssell',
        'wishlist', 'compare', 'cart', 'minicart', 'checkout',
    ];
    public const VARIANTS = ['auto', 'parent', 'selected'];
    public const ASSET_PATTERN = '~\Akramkit/productlabels/[a-f0-9]{32}\.(?:png|jpg|webp)\z~D';

    public const DESIGN = ['style', 'color', 'foreground', 'position', 'scale', 'border', 'radius', 'inset'];
    private const SIZES = ['scale' => [90, 150], 'border' => [-1, 6], 'radius' => [-1, 48], 'inset' => [0, 32]];

    private const DEFAULTS = [
        'scale' => 100, 'border' => -1, 'radius' => -1, 'inset' => 4, 'overrides' => [],
        'name' => '', 'recipe' => 'manual', 'text' => '', 'short_text' => '', 'detail' => '',
        'url' => '', 'image' => '', 'family' => 'offer', 'priority' => 20, 'style' => 'pill',
        'color' => '#006347', 'foreground' => '#ffffff', 'position' => 'price',
        'surfaces' => ['list', 'product'], 'stores' => [], 'groups' => [],
        'start' => 0, 'end' => 0, 'timezone' => 'UTC', 'all_products' => false,
        'skus' => [], 'exclude' => [], 'categories' => [], 'minimum' => 0, 'threshold' => 5,
        'conditions' => [], 'translations' => [], 'variant' => 'auto', 'confirmed' => false,
        'signal_window' => 'default',
    ];

    public function __construct(
        private readonly Conditions $conditions,
        private readonly AttributeCatalog $attributes
    ) {
    }

    public function normalize(array $input): array
    {
        if ($unknown = array_diff_key($input, self::DEFAULTS)) {
            throw new LocalizedException(__('Unknown campaign field: %1.', (string)array_key_first($unknown)));
        }

        $campaign = $input + self::DEFAULTS;
        $campaign['name'] = self::plain($campaign['name'], 'name', 100, true);
        $campaign['recipe'] = self::choice($campaign['recipe'], 'recipe', self::RECIPES);
        $campaign['style'] = self::choice($campaign['style'], 'style', self::STYLES);
        $campaign['position'] = self::choice($campaign['position'], 'position', self::POSITIONS);
        $campaign['variant'] = self::choice($campaign['variant'], 'variant', self::VARIANTS);
        $campaign['signal_window'] = self::choice($campaign['signal_window'], 'signal_window', ['default', ...SignalMetrics::WINDOWS]);
        foreach (['all_products', 'confirmed'] as $field) {
            if (!is_bool($campaign[$field])) {
                throw new LocalizedException(__('%1 must be true or false.', $field));
            }
        }

        $campaign['priority'] = self::integer($campaign['priority'], 'priority', -1000000, 1000000);
        $campaign['start'] = self::integer($campaign['start'], 'start', 0, 253402300799);
        $campaign['end'] = self::integer($campaign['end'], 'end', 0, 253402300799);
        if ($campaign['end'] && $campaign['end'] <= $campaign['start']) {
            throw new LocalizedException(__('End must be after start.'));
        }
        if (!is_string($campaign['timezone'])
            || !in_array($campaign['timezone'], \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true)
        ) {
            throw new LocalizedException(__('Select a valid IANA time zone.'));
        }

        foreach (['color', 'foreground'] as $field) {
            if (!is_string($campaign[$field]) || !preg_match('/\A#[0-9a-f]{6}\z/iD', $campaign[$field])) {
                throw new LocalizedException(__('%1 must use a six-digit hexadecimal color.', $field));
            }
            $campaign[$field] = strtolower($campaign[$field]);
        }
        $campaign['family'] = self::plain($campaign['family'], 'family', 48, true);
        if (!preg_match('/\A[a-z][a-z0-9_-]*\z/D', $campaign['family'])) {
            throw new LocalizedException(__('Family must begin with a lowercase letter and use letters, digits, dashes or underscores.'));
        }

        $campaign['surfaces'] = array_values(array_unique(array_map(
            static fn ($value) => self::choice($value, 'surfaces', self::SURFACES),
            self::listValues($campaign['surfaces'], 'surfaces', count(self::SURFACES))
        )));
        foreach (self::SIZES as $field => [$min, $max]) {
            $campaign[$field] = self::integer($campaign[$field], $field, $min, $max);
        }
        if (!is_array($campaign['overrides']) || array_diff_key($campaign['overrides'], array_flip(self::SURFACES))) {
            throw new LocalizedException(__('Select a valid surface for each design override.'));
        }
        foreach ($campaign['overrides'] as $surface => $design) {
            if (!is_array($design) || array_diff_key($design, array_flip(self::DESIGN))) {
                throw new LocalizedException(__('Use only supported design fields in a surface override.'));
            }
            foreach ($design as $key => $value) {
                if (isset(self::SIZES[$key])) {
                    self::integer($value, $key, ...self::SIZES[$key]);
                } elseif ($key === 'style' || $key === 'position') {
                    self::choice($value, $key, $key === 'style' ? self::STYLES : self::POSITIONS);
                } elseif (!is_string($value) || !preg_match('/\A#[0-9a-f]{6}\z/iD', $value)) {
                    throw new LocalizedException(__('A surface color must be a six-digit hexadecimal value.'));
                }
            }
        }
        $campaign['stores'] = self::ids($campaign['stores'], 'stores', 1);
        $campaign['groups'] = self::ids($campaign['groups'], 'groups', 0);
        $campaign['categories'] = self::ids($campaign['categories'], 'categories', 1);
        if (!$campaign['stores'] || !$campaign['surfaces']) {
            throw new LocalizedException(__('Select at least one store and one surface.'));
        }
        foreach (['skus', 'exclude'] as $field) {
            $campaign[$field] = array_values(array_unique(array_map(
                static fn ($sku) => self::plain($sku, $field, 64, true),
                self::listValues($campaign[$field], $field, 5000)
            )));
        }
        if (!$campaign['all_products'] && !$campaign['skus'] && !$campaign['categories']) {
            throw new LocalizedException(__('Select SKUs or categories, or choose All products explicitly.'));
        }

        $recipe = $campaign['recipe'];
        $campaign['minimum'] = self::number($campaign['minimum'], 'minimum', 0, $recipe === 'sale' ? 100 : 100000000);
        $campaign['threshold'] = self::number($campaign['threshold'], 'threshold', 0, 1000000);
        if (in_array($recipe, ['ending', 'low_stock', 'back_in_stock'], true) && !$campaign['threshold']) {
            throw new LocalizedException(__('This recipe needs a threshold greater than zero.'));
        }
        if ($recipe === 'exclusive'
            && (!$campaign['confirmed'] || $campaign['all_products'] || count($campaign['stores']) !== 1)
        ) {
            throw new LocalizedException(__('Confirm the exclusive selection and target it to one store.'));
        }
        if ($recipe === 'spotlight' && (!$campaign['categories'] || $campaign['all_products'])) {
            throw new LocalizedException(__('Category spotlight requires one or more explicitly selected categories.'));
        }
        if (in_array($recipe, SignalMetrics::RECIPES, true)) {
            if ($campaign['threshold'] < 1 || $campaign['threshold'] > 1000
                || floor($campaign['threshold']) !== $campaign['threshold']
            ) {
                throw new LocalizedException(__('Set a minimum of 1 to 1,000 distinct orders or reviews.'));
            }
            if ($campaign['variant'] === 'selected') {
                throw new LocalizedException(__('Product signals apply to the catalog product.'));
            }
            $campaign['variant'] = 'parent';
        }
        if (in_array($recipe, SignalMetrics::ORDER_RECIPES, true)
            && (count($campaign['categories']) !== 1 || $campaign['all_products'])
        ) {
            throw new LocalizedException(__('Choose one category for a category bestseller or trending label.'));
        }

        $campaign['conditions'] = $this->conditions->normalize($campaign['conditions']);
        $codes = $this->conditions->attributeCodes([$campaign]);
        if ($recipe === 'attribute' && !$codes) {
            throw new LocalizedException(__('The attribute recipe requires a product attribute condition.'));
        }
        $unavailable = array_diff($codes, array_keys($this->attributes->available($codes)));
        if ($unavailable) {
            throw new LocalizedException(__('These attributes are unavailable to storefront labels: %1.', implode(', ', $unavailable)));
        }

        foreach (['text', 'short_text', 'detail'] as $field) {
            $campaign[$field] = $this->copy($campaign[$field], $field, $recipe, $field === 'text');
        }
        $campaign['translations'] = $this->translations($campaign['translations'], $campaign['stores'], $recipe);
        $campaign['url'] = self::plain($campaign['url'], 'url', 2048);
        if ($campaign['url'] !== '' && !self::safeLink($campaign['url'])) {
            throw new LocalizedException(__('Use a storefront path starting with / or an HTTPS link without credentials.'));
        }
        $campaign['image'] = self::plain($campaign['image'], 'image', 128);
        if ($campaign['image'] !== '' && !preg_match(self::ASSET_PATTERN, $campaign['image'])) {
            throw new LocalizedException(__('Choose an image uploaded through Product Labels.'));
        }

        return array_replace(self::DEFAULTS, $campaign);
    }

    public static function plain(mixed $value, string $field, int $length, bool $required = false): string
    {
        if (!is_string($value) || !preg_match('//u', $value)
            || preg_match('/[<>\x00-\x1f\x7f]/u', $value) || mb_strlen($value) > $length
            || ($required && trim($value) === '')
        ) {
            throw new LocalizedException(__('%1 must be valid plain text of at most %2 characters.', $field, $length));
        }
        return trim($value);
    }

    public static function choice(mixed $value, string $field, array $choices): string
    {
        if (!is_string($value) || !in_array($value, $choices, true)) {
            throw new LocalizedException(__('Choose an allowed value for %1.', $field));
        }
        return $value;
    }

    public static function integer(mixed $value, string $field, int $min, int $max): int
    {
        if (!is_int($value) || $value < $min || $value > $max) {
            throw new LocalizedException(__('%1 must be an integer between %2 and %3.', $field, $min, $max));
        }
        return $value;
    }

    public static function number(mixed $value, string $field, float $min, float $max): float
    {
        if ((!is_int($value) && !is_float($value)) || !is_finite((float)$value) || $value < $min || $value > $max) {
            throw new LocalizedException(__('%1 must be a number between %2 and %3.', $field, $min, $max));
        }
        return (float)$value;
    }

    public static function listValues(mixed $value, string $field, int $limit): array
    {
        if (!is_array($value) || !array_is_list($value) || count($value) > $limit) {
            throw new LocalizedException(__('%1 must be a list of up to %2 values.', $field, $limit));
        }
        return $value;
    }

    public static function safeLink(string $url): bool
    {
        if (preg_match('/[\p{Z}\x00-\x1f\x7f\\\\]/u', $url)) {
            return false;
        }
        if (str_starts_with($url, '/')) {
            return !str_starts_with($url, '//') && !preg_match('~^/(?:%2f|%5c)~i', $url);
        }
        $parts = parse_url($url);
        return $parts !== false && ($parts['scheme'] ?? '') === 'https' && !empty($parts['host'])
            && !isset($parts['user']) && !isset($parts['pass']) && filter_var($url, FILTER_VALIDATE_URL) !== false;
    }

    private static function ids(mixed $value, string $field, int $min): array
    {
        return array_values(array_unique(array_map(
            static fn ($id) => self::integer($id, $field, $min, 2147483647),
            self::listValues($value, $field, 1000)
        )));
    }

    private function copy(mixed $value, string $field, string $recipe, bool $required = false): string
    {
        $length = ['text' => 140, 'short_text' => 60, 'detail' => 400][$field];
        $value = self::plain($value, $field, $length, $required);
        $allowed = ['{name}', '{sku}', '{end_date}'];
        if (in_array($recipe, SignalMetrics::ORDER_RECIPES, true)) {
            $allowed[] = '{sales_count}';
            $allowed[] = '{period_days}';
        }
        if (in_array($recipe, ['sale', 'amount', 'ending'], true)) {
            $allowed[] = '{percent}';
            $allowed[] = '{amount}';
        }
        if (strpbrk(str_replace($allowed, '', $value), '{}') !== false) {
            throw new LocalizedException(__('%1 contains an unsupported label variable.', $field));
        }
        return $value;
    }

    private function translations(mixed $value, array $stores, string $recipe): array
    {
        if (!is_array($value) || count($value) > count($stores)) {
            throw new LocalizedException(__('Translations must be grouped by a selected store.'));
        }
        $result = [];
        foreach ($value as $store => $translation) {
            if (!in_array($store, $stores, true) || !is_array($translation) || array_diff(
                array_keys($translation),
                ['text', 'short_text', 'detail']
            )) {
                throw new LocalizedException(__('Invalid translation store or copy field.'));
            }
            foreach ($translation as $field => $text) {
                $result[$store][$field] = $this->copy($text, $field, $recipe);
            }
        }
        return $result;
    }
}
