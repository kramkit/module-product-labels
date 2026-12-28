<?php
declare(strict_types=1);

namespace KramKit\ProductLabels\Model;

use KramKit\ProductLabels\Model\Storage\Access as StoreAccess;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Customer\Model\Group;
use Magento\Customer\Model\Group\Resolver as CustomerGroup;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

class Resolver
{
    public function __construct(
        private readonly Config $config,
        private readonly Campaigns $campaigns,
        private readonly Facts $facts,
        private readonly Engine $engine,
        private readonly StoreManagerInterface $stores,
        private readonly UserContextInterface $user,
        private readonly CustomerGroup $group,
        private readonly AuthorizationInterface $authorization,
        private readonly StoreAccess $adminScope,
        private readonly LoggerInterface $logger
    ) {
    }

    public function resolve(array $productIds, array $context): array
    {
        try {
            $scope = $this->shopper($context);
            if ($scope === null || !$this->config->enabled($scope['store'])) {
                return [];
            }
            $ids = $this->ids($productIds);
            if (!$ids) {
                return [];
            }
            $campaigns = array_values(array_filter(
                $this->campaigns->forProducts($scope['store'], $ids),
                static fn (array $campaign): bool => in_array($scope['surface'], $campaign['surfaces'], true)
                    && (!$campaign['groups'] || in_array($scope['group'], $campaign['groups'], true))
                    && $campaign['start'] <= $scope['time']
                    && (!$campaign['end'] || $campaign['end'] > $scope['time'])
            ));
            if (!$campaigns) {
                return [];
            }
            $result = [];
            foreach ($this->evaluate($campaigns, $ids, $scope) as $id => $evaluation) {
                $result[$id] = $evaluation['labels'];
            }
            return $result;
        } catch (\Throwable $exception) {
            $this->logger->warning('Product Labels could not read storefront labels.', ['exception' => $exception]);
            return [];
        }
    }

    /** Read the active revision set once. Multiple placements of one configurable share its family facts. */
    public function placements(array $batches, array $context, bool $withTransition): array
    {
        $output = [];
        $next = null;
        try {
            $scope = $this->shopper($context);
            if (!$batches || !$scope || !$this->config->enabled($scope['store'])) {
                return [[], null];
            }
            $productsInPage = [];
            foreach ($batches as $items) {
                $productsInPage += $items;
            }
            $snapshot = $this->campaigns->forProducts($scope['store'], array_keys($productsInPage));
            foreach ($batches as $surface => $products) {
                if (!in_array($surface, Validator::SURFACES, true)) {
                    continue;
                }
                $scope['surface'] = $surface;
                $scope['selection'] = [];
                $active = [];
                foreach ($snapshot as $rule) {
                    if (!in_array($surface, $rule['surfaces'], true)
                        || ($rule['groups'] && !in_array($scope['group'], $rule['groups'], true))
                    ) {
                        continue;
                    }
                    if ($withTransition) {
                        foreach ([$rule['start'], $rule['end']] as $at) {
                            if ($at > $scope['time'] && ($next === null || $at < $next)) {
                                $next = $at;
                            }
                        }
                    }
                    if ($rule['start'] <= $scope['time'] && (!$rule['end'] || $rule['end'] > $scope['time'])) {
                        $active[] = $rule;
                    }
                }
                if (!$active) {
                    continue;
                }
                $rules = $this->engine->prepare($active);
                foreach (array_chunk($this->ids(array_keys($products)), 100) as $ids) {
                    foreach ($this->facts->load($ids, $scope, $active) as $id => $fact) {
                        foreach ($products[$id] as $child => $indexes) {
                            if ($child && !isset($fact['variants'][$child])) {
                                continue;
                            }
                            $fact['selected_id'] = $child ?: null;
                            $labels = $this->engine->decide($rules, $fact, $scope, false)['labels'];
                            foreach ($indexes as $index) {
                                $output[$index] = $labels;
                            }
                        }
                    }
                }
            }
            return [$output, $next];
        } catch (\Throwable $e) {
            $this->logger->warning('The label placement batch could not be verified.', ['exception' => $e]);
            return [[], null];
        }
    }

    public function preview(array $campaigns, array $productIds, array $context): array
    {
        if (!$this->authorization->isAllowed('KramKit_ProductLabels::view')) {
            throw new LocalizedException(__('You are not authorized to preview product labels.'));
        }
        $store = $this->stores->getStore((int)($context['store'] ?? 0));
        if (!$store instanceof Store || !(int)$store->getId() || !$store->isActive()) {
            throw new LocalizedException(__('Choose an active store for the preview.'));
        }
        $this->adminScope->check([(int)$store->getId()]);
        $surface = Validator::choice($context['surface'] ?? 'list', 'surface', Validator::SURFACES);
        $currency = $context['currency'] ?? $store->getCurrentCurrencyCode();
        if (!in_array($currency, $store->getAvailableCurrencyCodes(true), true)) {
            throw new LocalizedException(__('Choose a currency available for the preview store.'));
        }
        return $this->evaluate($campaigns, $this->ids($productIds), [
            'store' => (int)$store->getId(), 'group' => (int)($context['group'] ?? Group::NOT_LOGGED_IN_ID),
            'time' => (int)($context['time'] ?? time()), 'surface' => $surface,
            'selection' => $this->selection($context['selection'] ?? []), 'currency' => $currency,
            'preview' => true, 'buyer' => 0,
        ]);
    }

    public function nextTransition(int $store, string $surface, ?int $time = null): ?int
    {
        try {
            $scope = $this->shopper(['store' => $store, 'surface' => $surface]);
            if ($scope === null || !$this->config->enabled($store)) {
                return null;
            }
            $next = null;
            $now = max($scope['time'], $time ?? 0);
            foreach ($this->campaigns->active($store) as $campaign) {
                if (!in_array($surface, $campaign['surfaces'], true)
                    || ($campaign['groups'] && !in_array($scope['group'], $campaign['groups'], true))
                ) {
                    continue;
                }
                foreach ([$campaign['start'], $campaign['end']] as $boundary) {
                    if ($boundary > $now && ($next === null || $boundary < $next)) {
                        $next = $boundary;
                    }
                }
            }
            return $next;
        } catch (\Throwable $exception) {
            $this->logger->warning('Product Labels could not determine the next campaign transition.', ['exception' => $exception]);
            return null;
        }
    }

    private function shopper(array $context): ?array
    {
        $store = $this->stores->getStore();
        if (!$store instanceof Store || !$store->isActive() || !(int)$store->getId()) {
            return null;
        }
        $storeId = (int)$store->getId();
        $surface = $context['surface'] ?? 'list';
        $currency = $store->getCurrentCurrencyCode();
        if (!in_array($surface, Validator::SURFACES, true) || !is_string($currency)
            || (isset($context['store']) && $context['store'] !== $storeId)
            || (isset($context['currency']) && $context['currency'] !== $currency)
        ) {
            return null;
        }
        $buyer = (int)$this->user->getUserType() === UserContextInterface::USER_TYPE_CUSTOMER
            ? (int)$this->user->getUserId() : 0;
        $group = $buyer ? $this->group->resolve($buyer) : Group::NOT_LOGGED_IN_ID;
        if ($group === null || (isset($context['group']) && $context['group'] !== $group)) {
            return null;
        }
        return [
            'store' => $storeId, 'group' => $group, 'time' => time(), 'surface' => $surface,
            'selection' => $this->selection($context['selection'] ?? []),
            'currency' => $currency, 'buyer' => $buyer,
        ];
    }

    private function evaluate(array $campaigns, array $ids, array $context): array
    {
        $result = [];
        $rules = $this->engine->prepare($campaigns);
        foreach (array_chunk($ids, 100) as $batch) {
            foreach ($this->facts->load($batch, $context, $campaigns) as $id => $fact) {
                $result[$id] = $this->engine->decide($rules, $fact, $context);
            }
        }
        return $result;
    }

    private function ids(array $ids): array
    {
        $valid = [];
        foreach ($ids as $id) {
            $value = $this->id($id);
            if ($value > 0) {
                $valid[$value] = $value;
            }
        }
        return array_values($valid);
    }

    private function selection(mixed $selection): array
    {
        $result = [];
        foreach (is_array($selection) ? $selection : [] as $parent => $child) {
            if ($this->id($parent) > 0) {
                $result[(int)$parent] = $this->id($child);
            }
        }
        return $result;
    }

    private function id(mixed $id): int
    {
        return ((is_int($id) && $id > 0) || (is_string($id) && ctype_digit($id))) && $id <= 2147483647 ? (int)$id : 0;
    }
}
