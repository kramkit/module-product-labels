<?php
declare(strict_types=1);

namespace KramKit\ProductLabels\Ui;

use KramKit\ProductLabels\Model\Storage\Access;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Customer\Api\GroupRepositoryInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;

class ReviewContext
{
    public function __construct(
        private readonly LocalTime $time,
        private readonly Access $access,
        private readonly StoreManagerInterface $stores,
        private readonly GroupRepositoryInterface $groups,
        private readonly ProductRepositoryInterface $products
    ) {
    }

    public function build(array $input, array $campaign): array
    {
        $storeId = filter_var($input['store'] ?? '', FILTER_VALIDATE_INT);
        $groupId = filter_var($input['group'] ?? '', FILTER_VALIDATE_INT);
        if ($storeId === false || $groupId === false || $storeId < 1 || $groupId < 0) {
            throw new LocalizedException(__('Choose a store view and customer group for the preview.'));
        }
        $this->access->check([$storeId]);
        $store = $this->stores->getStore($storeId);
        $this->groups->getById($groupId);
        $local = $this->string($input, 'local');
        $time = $this->time->parse(
            $local,
            $this->time->zone($campaign['timezone']),
            $this->string($input, 'offset'),
            (string) __('Preview date')
        );

        $context = [
            'store' => (int) $store->getId(), 'group' => $groupId, 'time' => $time ?: time(),
            'surface' => $this->string($input, 'surface') ?: 'list', 'currency' => $store->getCurrentCurrencyCode(),
            'selection' => [], 'preview' => true,
        ];
        if (!in_array($context['surface'], ['list', 'product', 'widget', 'related', 'upsell', 'crosssell',
            'wishlist', 'compare', 'cart', 'minicart', 'checkout'], true)) {
            throw new LocalizedException(__('Choose a supported preview placement.'));
        }
        $child = $this->string($input, 'child');
        $parent = $this->string($input, 'parent');
        if ($child !== '') {
            if ($parent === '') {
                throw new LocalizedException(__('Enter the parent SKU to preview a specific variant.'));
            }
            $parentProduct = $this->products->get($parent, false, $storeId);
            $childProduct = $this->products->get($child, false, $storeId);
            if ($parentProduct->getTypeId() !== 'configurable' || $parentProduct->getId() === $childProduct->getId()) {
                throw new LocalizedException(__('Choose a configurable parent and a different variant SKU.'));
            }
            $context['selection'][(int) $parentProduct->getId()] = (int) $childProduct->getId();
        }

        return $context;
    }

    private function string(array $input, string $key): string
    {
        return isset($input[$key]) && is_string($input[$key]) ? trim($input[$key]) : '';
    }
}
