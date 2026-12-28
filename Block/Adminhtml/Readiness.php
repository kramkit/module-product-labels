<?php
declare(strict_types=1);

namespace KramKit\ProductLabels\Block\Adminhtml;

use KramKit\ProductLabels\Model\Config;
use KramKit\ProductLabels\Model\Storage\Access;
use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Framework\App\Area;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Module\Manager;
use Magento\Framework\UrlInterface;
use Magento\Framework\View\Design\Theme\ThemeProviderInterface;
use Magento\Framework\View\DesignInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Theme\Model\DesignFactory;

class Readiness extends Template
{
    private const HYVA_CHECKOUT = 'hyva_themes_checkout/general/';

    public function __construct(
        Context $context,
        private readonly Access $access,
        private readonly Config $config,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly StoreManagerInterface $stores,
        private readonly DesignInterface $design,
        private readonly DesignFactory $scheduled,
        private readonly ThemeProviderInterface $themes,
        private readonly Manager $modules,
        private readonly ProductRepositoryInterface $products,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function can(string $resource): bool
    {
        return $this->_authorization->isAllowed($resource);
    }

    public function storeOptions(): array
    {
        $stores = [];
        foreach ($this->stores->getStores() as $store) {
            $id = (int) $store->getId();
            if ($this->access->allows([$id])) {
                $stores[$id] = $store->getWebsite()->getName() . ' / ' . $store->getName();
            }
        }
        return $stores;
    }

    public function inspect(int $storeId, string $sku): array
    {
        $this->access->check([$storeId]);
        $store = $this->stores->getStore($storeId);
        $reference = (string) $this->design->getConfigurationDesignTheme(Area::AREA_FRONTEND, ['store' => $storeId]);
        $scheduled = (string) $this->scheduled->create()->loadChange($storeId)->getDesign();
        $theme = $scheduled ?: $reference;
        $lineage = $this->lineage($theme);
        $hyva = count(array_filter($lineage, static fn (string $path): bool => str_starts_with($path, 'Hyva/'))) > 0;
        $referenceFamily = array_intersect($lineage, ['Hyva/default', 'Hyva/default-csp', 'Magento/luma']);
        $enabled = $this->config->enabled($storeId);
        $product = 0;
        $sampleError = '';
        if ($sku !== '') {
            try {
                $sample = $this->products->get($sku, false, $storeId);
                if ((int) $sample->getStatus() !== Status::STATUS_ENABLED
                    || !in_array((int) $sample->getVisibility(), [Visibility::VISIBILITY_IN_CATALOG,
                        Visibility::VISIBILITY_IN_SEARCH, Visibility::VISIBILITY_BOTH], true)
                    || !in_array((int) $store->getWebsiteId(), array_map('intval', $sample->getWebsiteIds()), true)
                ) {
                    throw new NoSuchEntityException(__('Unavailable product.'));
                }
                $product = (int) $sample->getId();
            } catch (NoSuchEntityException) {
                $sampleError = (string) __('Choose an enabled, individually visible SKU assigned to this website.');
            }
        }
        $issues = [];
        if (!$store->getIsActive()) {
            $issues[] = __('This store view is inactive. Enable it before checking a live storefront.');
        }
        if (!$enabled) {
            $issues[] = __('Storefront labels are disabled. Enable them in Product Labels configuration at this store scope.');
        }
        if (!$lineage) {
            $issues[] = __('Magento could not resolve the assigned storefront theme. Check Content → Design → Configuration and deploy its assets.');
        } elseif (!$referenceFamily || count($lineage) > 2 || !in_array($lineage[0], $referenceFamily, true)) {
            $issues[] = __('Test this custom theme’s native cards and image anchors. A layout or template override can remove them.');
        }
        if ($hyva && !$this->modules->isEnabled('Hyva_Theme')) {
            $issues[] = __('The assigned Hyvä theme is present but its Magento theme module is disabled. Check deployment and module status.');
        }
        $checkout = $this->checkout($storeId, $hyva);
        $productUrl = $product ? $this->storeUrl($store, 'catalog/product/view/id/' . $product . '/') : '';
        $search = $this->storeUrl($store, 'catalogsearch/result/', $product ? ['q' => $sku] : []);
        return [
            'code' => $store->getCode(), 'enabled' => $enabled, 'active' => $store->getIsActive(),
            'theme' => implode(' → ', $lineage), 'scheduled' => $scheduled !== '',
            'checkout' => $checkout, 'issues' => $issues, 'sample_error' => $sampleError, 'product_id' => $product,
            'surfaces' => $this->surfaces($store, $productUrl, $search, $hyva),
        ];
    }

    private function lineage(string $reference): array
    {
        if ($reference === '') {
            return [];
        }
        $theme = ctype_digit($reference)
            ? $this->themes->getThemeById((int) $reference)
            : $this->themes->getThemeByFullPath(str_starts_with($reference, 'frontend/') ? $reference : 'frontend/' . $reference);
        $paths = [];
        while ($theme && $theme->getThemePath() && !in_array($theme->getThemePath(), $paths, true)) {
            $paths[] = (string) $theme->getThemePath();
            $theme = $theme->getParentTheme();
        }
        return $paths;
    }

    private function checkout(int $store, bool $hyva): array
    {
        if (!$hyva) {
            return ['label' => __('Magento checkout'), 'advice' => __('Verify the native order summary with a guest cart.')];
        }
        if (!$this->modules->isEnabled('Hyva_Checkout')) {
            return ['label' => __('Hyvä Checkout module unavailable'),
                'advice' => __('Confirm that the store uses the native Magento fallback checkout and test its order summary.')];
        }
        $desktop = (string) $this->scopeConfig->getValue(self::HYVA_CHECKOUT . 'checkout', ScopeInterface::SCOPE_STORE, $store);
        $mobile = $this->scopeConfig->isSetFlag(self::HYVA_CHECKOUT . 'mobile/enable', ScopeInterface::SCOPE_STORE, $store)
            ? (string) $this->scopeConfig->getValue(self::HYVA_CHECKOUT . 'mobile/checkout', ScopeInterface::SCOPE_STORE, $store)
            : $desktop;
        return [
            'label' => __('Desktop: %1 · Mobile: %2', $desktop ?: __('Unspecified'), $mobile ?: __('Unspecified')),
            'advice' => __('Test the order summary with an active cart for each configured checkout. A custom renderer needs the quote line marker.'),
        ];
    }

    private function surfaces(Store $store, string $product, string $search, bool $hyva): array
    {
        return [
            'product' => [__('Product page'), $product, (bool) $product, __('Product layout marker; native name, price and gallery.')],
            'list' => [__('Category and search'), $search, (bool) $product,
                __('Native catalog cards. Check your category pages and filtered results separately.')],
            'widget' => [__('Product widgets'), $this->storeUrl($store, ''), true,
                __('Supported native image roles. Check a published page with the widget installed.')],
            'related' => [__('Related products'), $product, (bool) $product,
                $hyva ? __('Native related slider on the sample product.') : __('Native related cards on the sample product.')],
            'upsell' => [__('Upsells'), $product, (bool) $product,
                $hyva ? __('Native upsell slider on the sample product.') : __('Native upsell cards on the sample product.')],
            'crosssell' => [__('Cross-sells'), $this->storeUrl($store, 'checkout/cart/'), false,
                __('Add a product with configured cross-sells and check the cart’s native cards.')],
            'wishlist' => [__('Wish list'), $this->storeUrl($store, 'wishlist/'), false,
                __('Sign in with a test customer and add the sample product to the wish list.')],
            'compare' => [__('Product comparison'), $this->storeUrl($store, 'catalog/product_compare/index/'), false,
                __('Add a sample product to comparison and check its native comparison card.')],
            'cart' => [__('Cart'), $this->storeUrl($store, 'checkout/cart/'), false,
                __('Use a test cart. Verify quote-line labels, native price, quantity and removal.')],
            'minicart' => [__('Mini cart'), $product, false,
                __('Add the sample product and open the cart drawer. Verify the label after quantity changes.')],
            'checkout' => [__('Checkout'), $this->storeUrl($store, 'checkout/'), false,
                __('Use a test cart, expand the order summary and verify the quote-line label.')],
        ];
    }

    private function storeUrl(Store $store, string $route, array $query = []): string
    {
        $base = $store->getBaseUrl(UrlInterface::URL_TYPE_LINK, $store->isFrontUrlSecure());
        $scheme = parse_url($base, PHP_URL_SCHEME);
        if (!in_array($scheme, ['http', 'https'], true)) {
            throw new LocalizedException(__('Configure an HTTP or HTTPS storefront base URL for this store.'));
        }
        return rtrim($base, '/') . '/' . $route . '?' . http_build_query(['___store' => $store->getCode()] + $query);
    }
}
