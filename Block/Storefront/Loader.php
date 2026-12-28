<?php
declare(strict_types=1);

namespace KramKit\ProductLabels\Block\Storefront;

use KramKit\ProductLabels\Model\Storage\PageTags;
use Magento\Catalog\Model\Category;
use Magento\Catalog\Model\Product;
use Magento\Framework\DataObject\IdentityInterface;
use Magento\Framework\View\Element\Template;
use Magento\Store\Model\ScopeInterface;

class Loader extends Template implements IdentityInterface
{
    private array $dependencies = [];

    protected function _toHtml(): string
    {
        return $this->_scopeConfig->isSetFlag('kramkit_productlabels/general/enabled', ScopeInterface::SCOPE_STORE)
            ? parent::_toHtml() : '';
    }

    public function watch(array $products, array $categories): void
    {
        foreach ($products as $id) {
            $this->dependencies[] = Product::CACHE_TAG . '_' . (int)$id;
        }
        foreach ($categories as $id) {
            $this->dependencies[] = Category::CACHE_TAG . '_' . (int)$id;
        }
    }

    /** Keep the small default stylesheet off the critical request path. Respect larger theme replacements. */
    public function criticalCss(): string
    {
        try {
            $css = $this->_assetRepo->createAsset('KramKit_ProductLabels::css/labels.css')->getContent();
            if (is_string($css) && strlen($css) <= 8192
                && !preg_match('~</style|@import|url\\s*\\(~i', $css)
            ) {
                return $css;
            }
        } catch (\Throwable $error) {
            $this->_logger->warning('Product Labels will request the deployed stylesheet.', ['exception' => $error]);
        }
        return '';
    }

    public function getStoreCode(): string
    {
        return (string)$this->_storeManager->getStore()->getCode();
    }

    public function getIdentities(): array
    {
        // Empty pages need the identity too, including before the first campaign is published.
        return [PageTags::tag((int)$this->_storeManager->getStore()->getId()), ...$this->dependencies];
    }
}
