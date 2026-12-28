<?php
declare(strict_types=1);

namespace KramKit\ProductLabels\Block\Adminhtml;

use KramKit\ProductLabels\Model\Campaigns;
use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use Magento\Catalog\Model\Product;
use Magento\Framework\Registry;

class ProductAssignments extends Template
{
    public function __construct(
        Context $context,
        private readonly Registry $registry,
        private readonly Campaigns $campaigns,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function product(): ?Product
    {
        $product = $this->registry->registry('current_product');
        return $this->can('view') && $product instanceof Product && $product->getId() ? $product : null;
    }

    public function can(string $permission): bool
    {
        return $this->_authorization->isAllowed('KramKit_ProductLabels::' . $permission);
    }

    public function choices(Product $product): array
    {
        $sku = (string) $product->getSku();
        $categories = $product->getCategoryIds();
        $records = [];
        foreach ($this->campaigns->list() as $record) {
            $draft = $record['draft'];
            if (in_array($sku, $draft['exclude'], true)) {
                $status = __('Explicitly excluded');
            } elseif (in_array($sku, $draft['skus'], true)) {
                $status = __('Explicitly included');
            } elseif ($draft['all_products'] || array_intersect($categories, $draft['categories'])) {
                $status = __('In product scope');
            } else {
                $status = __('Outside product scope');
            }
            $records[] = ['id' => $record['id'], 'name' => $draft['name'], 'state' => $status,
                'pin' => !in_array($sku, $draft['skus'], true) && !in_array($sku, $draft['exclude'], true)];
        }

        return $records;
    }
}
