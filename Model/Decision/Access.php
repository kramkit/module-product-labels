<?php
declare(strict_types=1);

namespace KramKit\ProductLabels\Model\Decision;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Module\Manager;
use Magento\Framework\ObjectManagerInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\Store;
use Psr\Log\LoggerInterface;

class Access
{
    public function __construct(
        private readonly Manager $modules,
        private readonly ScopeConfigInterface $config,
        private readonly ObjectManagerInterface $objects,
        private readonly LoggerInterface $logger
    ) {
    }

    /** Unknown access must not be exposed to shoppers. */
    public function actions(array $ids, array $context): array
    {
        if ($this->modules->isEnabled('Magento_CatalogPermissions')) {
            return [];
        }
        if (!$this->modules->isEnabled('KramKit_CatalogPermissions')) {
            return array_fill_keys($ids, 'allow');
        }
        try {
            $policies = $this->objects->get('KramKit\CatalogPermissions\Model\Policies');
            $store = (int)$context['store'];
            if (!$policies->hasActiveRules($store)) {
                return array_fill_keys($ids, 'allow');
            }
            $policy = $policies->get($store, (int)$context['group'], (int)($context['buyer'] ?? 0));
            $result = [];
            foreach ($ids as $id) {
                $result[$id] = $policy->action($id);
            }
            return $result;
        } catch (\Throwable $exception) {
            $this->logger->warning('Product Labels could not verify catalog permissions.', ['exception' => $exception]);
            return [];
        }
    }

    /** Active agreements keep the affected catalog price out of the shared offer calculation. */
    public function privatePrices(Store $store, int $buyer, array $ids): array
    {
        if (!$buyer || !$ids || !$this->modules->isEnabled('KramKit_CustomerSpecificPricing')
            || !$this->config->isSetFlag('kramkit_customer_pricing/general/enabled', ScopeInterface::SCOPE_STORE, $store->getId())
        ) {
            return [];
        }
        try {
            $lookup = $this->objects->get('KramKit\CustomerSpecificPricing\Model\Pricing\AgreementLookup');
            return $lookup->active($store, $buyer, $ids, maxQty: 1.0);
        } catch (\Throwable $exception) {
            $this->logger->warning('Product Labels could not verify the price audience.', ['exception' => $exception]);
            return array_fill_keys($ids, true);
        }
    }

    public function priceMayBeHidden(Store $store, mixed $msrp): bool
    {
        return $this->modules->isEnabled('Magento_Msrp') && is_numeric($msrp) && $msrp > 0
            && $this->config->isSetFlag('sales/msrp/enabled', ScopeInterface::SCOPE_STORE, $store->getId());
    }
}
