<?php
declare(strict_types=1);

namespace KramKit\ProductLabels\Model\Decision;

use KramKit\ProductLabels\Model\Engine;
use Magento\Catalog\Helper\Data as Catalog;
use Magento\Catalog\Model\Product;
use Magento\CatalogRule\Model\ResourceModel\Rule;
use Magento\Customer\Api\GroupRepositoryInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Pricing\PriceCurrencyInterface;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Store\Api\Data\WebsiteInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\Store;
use Magento\Tax\Model\Config as TaxConfig;
use Psr\Log\LoggerInterface;

class Prices
{
    public function __construct(
        private readonly ResourceConnection $resources,
        private readonly Rule $rules,
        private readonly TimezoneInterface $timezone,
        private readonly TaxConfig $tax,
        private readonly ScopeConfigInterface $config,
        private readonly Catalog $catalog,
        private readonly GroupRepositoryInterface $groups,
        private readonly PriceCurrencyInterface $currency,
        private readonly LoggerInterface $logger
    ) {
    }

    public function load(array $products, Store $store, array $context): array
    {
        if (!$products || $this->config->isSetFlag('tax/weee/enable', ScopeInterface::SCOPE_STORE, $store->getId())
            || in_array($context['surface'], Engine::QUOTE_SURFACES, true)
        ) {
            return [];
        }
        try {
            $ids = array_keys($products);
            $website = (int)$store->getWebsiteId();
            $group = (int)$context['group'];
            $code = $context['currency'];
            $targetCurrency = $this->currency->getCurrency($store, $code);
            if ($targetCurrency->getCode() !== $code) {
                return [];
            }
            $date = $this->timezone->scopeDate((int)$store->getId(), $context['time'], true);
            $rulePrices = $this->rules->getRulePrices($date, $website, $group, $ids);
            $index = $this->index($ids, $website, $group);
            $taxGroup = (int)$this->groups->getById($group)->getTaxClassId();
            $display = (int)$this->tax->getPriceDisplayType($store);
            $locale = (string)$this->config->getValue('general/locale/code', ScopeInterface::SCOPE_STORE, $store->getId());
            $formatter = new \NumberFormatter($locale ?: 'en_US', \NumberFormatter::CURRENCY);
            $formatter->setAttribute(\NumberFormatter::FRACTION_DIGITS, 2);
            $forecast = !empty($context['preview']) && abs($context['time'] - time()) > 15;
            $specialZone = $this->timezone->scopeDate(
                WebsiteInterface::ADMIN_CODE,
                $context['time'],
                true
            )->getTimezone();

            $prices = [];
            foreach ($products as $id => $product) {
                if (!isset($index[$id])) {
                    continue;
                }
                if ($product->getTypeId() === 'configurable') {
                    $prices[$id] = ['index' => $index[$id]];
                    continue;
                }
                $product->setCustomerGroupId($group);
                $price = $this->baseAmounts(
                    $product,
                    $index[$id],
                    $rulePrices[$id] ?? null,
                    $context['time'],
                    $specialZone,
                    $forecast
                );
                if ($price === null) {
                    continue;
                }
                [$regular, $sources, $end] = $price;
                $regularDisplay = (float)$this->currency->convert($regular, $store, $targetCurrency);
                $final = $regularDisplay;
                foreach ($sources as $source => $amount) {
                    if ($amount < $regular) {
                        $final = min($final, $this->currency->convertAndRound(
                            $amount, $store, $targetCurrency, $source === 'rule' ? 4 : 2
                        ));
                    }
                }
                $displayPrice = $this->display($product, $regularDisplay, $final, $display, $taxGroup, $store);
                if (!$displayPrice) {
                    continue;
                }
                $saving = $displayPrice['amount_minor'];
                $formatted = $saving === null ? null : $formatter->formatCurrency($saving / 100, $code);
                $prices[$id] = $displayPrice + [
                    'formatted_amount' => is_string($formatted) ? $formatted : null,
                    'offer_end' => $end,
                    'price_until' => $context['time'] + 30,
                    'base_regular' => $regular,
                    'base_final' => min($regular, ...array_values($sources)),
                ];
            }
            return $prices;
        } catch (\Throwable $exception) {
            $this->logger->warning('Product Labels could not verify catalog prices.', ['exception' => $exception]);
            return [];
        }
    }

    private function index(array $ids, int $website, int $group): array
    {
        $connection = $this->resources->getConnection();
        $rows = $connection->fetchAll($connection->select()->from(
            $this->resources->getTableName('catalog_product_index_price'),
            ['entity_id', 'price', 'final_price', 'min_price', 'max_price']
        )->where('entity_id IN (?)', $ids)->where('website_id = ?', $website)->where('customer_group_id = ?', $group));
        return array_column($rows, null, 'entity_id');
    }

    private function baseAmounts(
        Product $product,
        array $index,
        mixed $rule,
        int $time,
        \DateTimeZone $zone,
        bool $forecast
    ): ?array
    {
        if (!in_array($product->getTypeId(), Inventory::SIMPLE_TYPES, true)
            || $product->getRequiredOptions() || $product->getHasOptions() || $product->getLinksPurchasedSeparately()
            || !is_numeric($product->getPrice()) || !is_array($product->getData('tier_price'))
            || !is_numeric($index['final_price'])
        ) {
            return null;
        }
        $regular = (float)$product->getPrice();
        $tier = (float)$product->getTierPrice(1);
        $rulePrice = $rule > 0 ? (float)$rule : $regular;
        $from = $this->specialDate($product->getSpecialFromDate(), $zone);
        $end = $this->specialDate($product->getSpecialToDate(), $zone, true);
        $special = ($from <= $time && (!$end || $end > $time) && is_numeric($product->getSpecialPrice()))
            ? (float)$product->getSpecialPrice() : $regular;
        $final = min($regular, $tier, $rulePrice, $special);
        if ($regular < 0 || $final < 0 || !is_numeric($index['price'])
            || abs((float)$index['price'] - $regular) > 0.0001
            || (!$forecast && abs((float)$index['final_price'] - $final) > 0.0001)
        ) {
            return null;
        }

        $verifiedEnd = $end > $time && $special === $final && $special < min($regular, $tier, $rulePrice) ? $end : 0;
        return [$regular, ['tier' => $tier, 'special' => $special, 'rule' => $rulePrice], $verifiedEnd];
    }

    private function display(Product $product, float $regular, float $final, int $display, int $taxGroup, Store $store): array
    {
        $basis = match ($display) {
            TaxConfig::DISPLAY_TYPE_INCLUDING_TAX => [true],
            TaxConfig::DISPLAY_TYPE_BOTH => [true, false],
            default => [false],
        };
        $pairs = [];
        foreach ($basis as $including) {
            $regularDisplay = (float)$this->catalog->getTaxPrice(
                $product, $regular, $including, ctc: $taxGroup, store: $store, roundPrice: false
            );
            $finalDisplay = (float)$this->catalog->getTaxPrice(
                $product, $final, $including, ctc: $taxGroup, store: $store, roundPrice: false
            );
            $regularMinor = $this->minor($regularDisplay);
            $finalMinor = $this->minor($finalDisplay);
            if ($regularMinor === null || $finalMinor === null || $finalMinor > $regularMinor) {
                return [];
            }
            $difference = $regularMinor - $finalMinor;
            $pairs[] = [
                'regular_minor' => $regularMinor,
                'final_minor' => $finalMinor,
                'amount_minor' => $difference,
                'percent' => $regularMinor ? intdiv(100 * $difference, $regularMinor) : 0,
            ];
        }
        $first = $pairs[0];
        if (isset($pairs[1])) {
            foreach ($first as $key => $value) {
                if ($pairs[1][$key] !== $value) {
                    $first[$key] = null;
                }
            }
        }
        return $first;
    }

    private function specialDate(mixed $value, \DateTimeZone $zone, bool $end = false): int
    {
        if (!is_string($value) || !preg_match('/\A\d{4}-\d{2}-\d{2}(?: \d{2}:\d{2}:\d{2})?\z/D', $value)
            || str_starts_with($value, '0000-')
        ) {
            return 0;
        }
        // Magento's special price intervals use the Admin time zone. Midnight end dates include that day.
        $date = new \DateTimeImmutable($value, $zone);
        if ($end && $date->format('H:i:s') === '00:00:00') {
            $date = $date->modify('+1 day');
        }
        return $date->getTimestamp();
    }

    private function minor(float $value): ?int
    {
        if (!is_finite($value) || $value < 0 || $value > 1000000000) {
            return null;
        }
        return (int)round($value * 100, 0, PHP_ROUND_HALF_UP);
    }
}
