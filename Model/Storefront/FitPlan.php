<?php
declare(strict_types=1);

namespace KramKit\ProductLabels\Model\Storefront;

use KramKit\ProductLabels\Model\Review;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\ResourceModel\Category\CollectionFactory;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\StoreManagerInterface;

/** Build a bounded set of isolated, one-use guest previews. Only native store routes are eligible. */
class FitPlan
{
    public function __construct(
        private readonly Review $review,
        private readonly ThemeTicket $tickets,
        private readonly StoreManagerInterface $stores,
        private readonly ProductRepositoryInterface $products,
        private readonly CollectionFactory $categories
    ) {
    }

    public function create(array $draft, int $campaign, array $context, string $sku, int $category, int $related): string
    {
        $storeId = $context['store'];
        $store = $this->stores->getStore($storeId);
        $base = rtrim($store->getBaseUrl(UrlInterface::URL_TYPE_LINK, $store->isFrontUrlSecure()), '/') . '/';
        $query = '?___store=' . rawurlencode($store->getCode()) . '&kpl_preview=1';
        $context['group'] = 0;
        $context['selection'] = [];
        $cases = [];
        $product = 0;
        foreach (['product', 'list', 'related', 'upsell', 'widget'] as $surface) {
            if (!in_array($surface, $draft['surfaces'], true)
                || (!$related && in_array($surface, ['related', 'upsell'], true))) {
                continue;
            }
            $context['surface'] = $surface;
            $row = $this->review->compare($draft, $campaign, $context, [$sku], 1)['rows'][0] ?? null;
            if (!$row || $row['status'] !== 'shown') {
                $cases[] = ['kind' => $surface, 'skip' => 'ineligible'];
                continue;
            }
            $product = (int)$row['id'];
            $routes = match ($surface) {
                'product' => ['product' => 'catalog/product/view/id/' . $product . '/' . $query],
                'list' => ['search' => 'catalogsearch/result/' . $query . '&q=' . rawurlencode($sku)],
                'widget' => ['widget' => $query],
                default => [$surface => 'catalog/product/view/id/' . $related . '/' . $query],
            };
            if ($surface === 'list') {
                $assigned = $this->products->getById($product, false, $storeId)->getCategoryIds();
                if (!$category && $assigned) {
                    $root = (int)$store->getRootCategoryId();
                    $category = (int)$this->categories->create()->setStoreId($storeId)
                        ->addAttributeToFilter('entity_id', ['in' => $assigned])
                        ->addAttributeToFilter('path', ['like' => '1/' . $root . '/%'])
                        ->addAttributeToFilter('is_active', 1)
                        ->setOrder('level', 'DESC')->setOrder('entity_id', 'ASC')
                        ->setPageSize(1)->getFirstItem()->getId();
                }
                if ($category) {
                    $routes['category'] = 'catalog/category/view/id/' . $category . '/' . $query;
                } else {
                    $cases[] = ['kind' => 'category', 'skip' => 'category'];
                }
            }
            foreach ($routes as $kind => $path) {
                foreach ([390, 1440] as $width) {
                    $token = $this->tickets->issue($storeId, $product, $row['after_labels'], $surface);
                    $cases[] = ['kind' => $kind, 'width' => $width, 'url' => $base . $path,
                        'fragment' => '#kpl-preview=' . $token . '&probe=' . $surface . '-' . $product];
                }
            }
        }
        if (!$product) {
            throw new LocalizedException(__('The guest draft does not appear on these pages. Check its SKU, time, placements and competing campaigns.'));
        }
        $plan = ['name' => $draft['name'], 'store' => $store->getCode(), 'sku' => $sku,
            'campaign' => $campaign, 'cases' => $cases, 'at' => gmdate('Y-m-d H:i:s', $context['time'])];
        $key = $this->tickets->issue($storeId, 0, $plan, 'fit');
        return $base . 'productlabels/label/fit/?___store=' . rawurlencode($store->getCode()) . '#kpl-fit=' . $key;
    }
}
