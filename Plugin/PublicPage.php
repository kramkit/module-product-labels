<?php
declare(strict_types=1);

namespace KramKit\ProductLabels\Plugin;

use KramKit\ProductLabels\Block\Storefront\Loader;
use KramKit\ProductLabels\Model\Engine;
use KramKit\ProductLabels\Model\Storage\Publication;
use KramKit\ProductLabels\Model\Storage\StaticFacts;
use KramKit\ProductLabels\Model\Storefront\Caption;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Escaper;
use Magento\Framework\Module\Manager;
use Magento\Framework\View\Helper\SecureHtmlRenderer;
use Magento\Framework\View\Layout;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Resolve the module's own placeholders once after block caching and before full-page caching.
 * An ambiguous placement or any private dependency keeps the original private batch intact.
 */
class PublicPage
{
    private const START = '<!--kramkit:loader-->';
    private const END = '<!--/kramkit:loader-->';
    private const PHOTO = '~<span hidden data-kramkit-label-product="(\d+)" data-kramkit-label-surface="([a-z]+)"'
        . ' data-kramkit-label-configurable="([01])"(?: data-kramkit-label-selected="0"'
        . ' data-kramkit-label-item="0")?></span>(\s*</a>)?~';
    private const PRICE = '~<span hidden data-kramkit-price="(\d+)"></span>~';

    public function __construct(
        private readonly StoreManagerInterface $stores,
        private readonly RequestInterface $request,
        private readonly Manager $modules,
        private readonly ScopeConfigInterface $config,
        private readonly Publication $publication,
        private readonly StaticFacts $facts,
        private readonly Engine $engine,
        private readonly Caption $caption,
        private readonly SecureHtmlRenderer $renderer,
        private readonly Escaper $escaper,
        private readonly LoggerInterface $logger
    ) {
    }

    public function afterGetOutput(Layout $subject, string $html): string
    {
        if (!str_contains($html, self::START) || !str_contains($html, self::END)) {
            return $html;
        }
        try {
            $store = $this->stores->getStore();
            if (!$store instanceof Store || $this->request->getParam('kpl_preview')
                || !$this->config->isSetFlag('kramkit_productlabels/general/static_rendering',
                    ScopeInterface::SCOPE_STORE, $store->getId())
                || $this->modules->isEnabled('Magento_CatalogPermissions')
                || $this->modules->isEnabled('KramKit_CatalogPermissions')
                || $this->config->isSetFlag('kramkit_productlabels/insights/enabled',
                    ScopeInterface::SCOPE_STORE, $store->getId())
            ) {
                return $html;
            }
            $loader = $subject->getBlock('kramkit.product.labels.loader');
            if (!$loader instanceof Loader) {
                return $html;
            }
            // The existing candidate index includes both the parent and its children. A single
            // configurable page can postpone its first private lookup when every possible
            // product-page label needs a selected child. Keep the loader for later placements.
            if (substr_count($html, 'data-kramkit-label-product="') === 1
                && preg_match(self::PHOTO, $html, $marker) && $marker[2] === 'product' && $marker[3] === '1'
            ) {
                $id = (int)$marker[1];
                $candidates = $this->publication->active((int)$store->getId(), [$id]);
                if (!$candidates && !$this->publication->hasAny((int)$store->getId())) {
                    return $this->finish($html, []);
                }
                foreach ($candidates as $candidate) {
                    if (in_array('product', $candidate['surfaces'], true) && $candidate['variant'] !== 'selected') {
                        return $html;
                    }
                }
                $loader->watch([$id], []);
                $html = str_replace($marker[0], str_replace('<span hidden ',
                    '<span hidden data-kramkit-await-selection="1" ', $marker[0]), $html);
                return $loader->getData('after_gallery') ? $this->afterGallery($html) : $html;
            }
            $rules = $this->publication->active((int)$store->getId());
            return $this->render($html, $store, $loader, $rules) ?? $this->deferred($html, $rules);
        } catch (\Throwable $error) {
            $this->logger->warning('Product Labels will use the private renderer.', ['exception' => $error]);
            return $html;
        }
    }

    /**
     * Keep the original external script (including any integrity attributes) inert during
     * gallery startup. Early input wins over the idle fallback. Preselected controls
     * are read from the native form on discovery even when the theme initialized first.
     */
    private function afterGallery(string $html): string
    {
        $start = strpos($html, '<script data-kramkit-runtime ', strpos($html, self::START));
        $end = strpos($html, self::END);
        if ($start === false || $start >= $end) {
            return $html;
        }
        $script = trim(substr($html, $start, $end - $start));
        if (!preg_match('~^<script [^>]+></script>$~D', $script)) {
            return $html;
        }
        $activate = <<<'JS'
(() => {
    const template = document.querySelector('template[data-kramkit-gallery]');
    if (!template) return;
    const events = ['pointerdown', 'keydown', 'change', 'focusin', 'configurable-selection-changed',
        'kramkit-label-selection', 'kramkit-labels:refresh', 'toggle-cart'];
    const timer = setTimeout(load, 1200);
    function load() {
        if (!template.isConnected) return;
        clearTimeout(timer);
        for (const name of events) window.removeEventListener(name, load, true);
        template.replaceWith(document.importNode(template.content, true));
    }
    for (const name of events) window.addEventListener(name, load, true);
    // A theme can restore checked options before this listener is installed.
    if (location.hash || document.querySelector(
        '#product_addtocart_form input[data-attribute-id]:checked, ' +
        '#product_addtocart_form select[data-attribute-id] option:checked[value]:not([value=""])'
    )) load();
})();
JS;
        // With no initial badge the default inline sheet can wait in the same fragment.
        // Leave externally linked or customized markup in its original location.
        $style = '';
        if (preg_match('~<style data-kramkit-style="1"[^>]*>[^<]*</style>~', $html, $match, PREG_OFFSET_CAPTURE)
            && $match[0][1] < $start
        ) {
            $style = $match[0][0];
        }
        $html = substr_replace($html, '<template data-kramkit-gallery>' . $style . $script . '</template>'
            . $this->renderer->renderTag('script', [], $activate, false), $start, $end - $start);
        return $style !== '' ? substr_replace($html, '', $match[0][1], strlen($style)) : $html;
    }

    /**
     * Keep a single line beside list prices when a public all-catalog fallback will fill that slot.
     * The spacer contains no marketing text and cannot disclose the eligibility of a private offer.
     */
    private function deferred(string $html, array $rules): string
    {
        if (!str_contains($html, 'data-kramkit-label-surface="list"')) {
            return $html;
        }
        foreach ($rules as $rule) {
            if (!self::shareable($rule) || !$rule['all_products'] || $rule['exclude']
                || !in_array('list', $rule['surfaces'], true) || $rule['variant'] === 'selected'
                || ($rule['overrides']['list']['position'] ?? $rule['position']) !== 'price'
            ) {
                continue;
            }
            preg_match_all(self::PHOTO, $html, $photos, PREG_SET_ORDER);
            $ids = [];
            foreach ($photos as $photo) {
                if ($photo[2] === 'list') {
                    $ids[$photo[1]] = true;
                }
            }
            return preg_replace_callback(self::PRICE, static fn ($match) => isset($ids[$match[1]])
                ? '<span class="kpl-slot kpl-reserve" aria-hidden="true"></span>'
                : '', $html) ?? $html;
        }
        return $html;
    }

    private function render(string $html, Store $store, Loader $loader, array $rules): ?string
    {
        $storeId = (int)$store->getId();
        if (!$rules) {
            return $this->finish($html, []);
        }
        if (!preg_match_all(self::PHOTO, $html, $photos, PREG_SET_ORDER)
            || count($photos) !== substr_count($html, 'data-kramkit-label-product="')
            || (str_contains($html, 'data-slider-type=') && str_contains($html, 'data-kramkit-label-surface="list"'))
        ) {
            return null;
        }
        $ids = [];
        foreach ($photos as [, $id, $surface, $configurable]) {
            if ($configurable !== '0' || in_array($surface, Engine::QUOTE_SURFACES, true)) {
                return null;
            }
            if (isset($ids[(int)$id])) {
                return null;
            }
            $ids[(int)$id] = $surface;
        }
        if (count($ids) > 120) {
            return null;
        }
        $categories = $public = $deferredSkus = [];
        $targets = 0;
        foreach ($rules as $rule) {
            if (!self::shareable($rule)) {
                // A drawer can contain other products. Keep its loader even on an unrelated page.
                $targets += count($rule['skus']);
                if ($rule['all_products'] || $rule['categories'] || !$rule['skus'] || $targets > 5000
                    || array_intersect(Engine::QUOTE_SURFACES, $rule['surfaces'])
                ) {
                    return null;
                }
                foreach ($rule['skus'] as $sku) {
                    $deferredSkus[$sku] = true;
                }
                continue;
            }
            $public[] = $rule;
            foreach ($rule['categories'] as $category) {
                $categories[$category] = true;
            }
            if (count($categories) > 100) {
                return null;
            }
        }
        if (!$public) {
            return null;
        }

        $context = ['store' => $storeId, 'buyer' => 0, 'group' => 0, 'time' => time()];
        $products = $this->facts->load(array_keys($ids), $context + ['placements' => $ids], $public, $store);
        if ($products === null) {
            return null;
        }
        // Prove disjoint targeting with the same simple-product read. Missing facts are inconclusive.
        if ($deferredSkus) {
            foreach ($ids as $id => $surface) {
                if (!isset($products[$id]['sku']) || isset($deferredSkus[$products[$id]['sku']])) {
                    return null;
                }
            }
        }
        $prepared = $this->engine->prepare($public);
        $prices = $overlays = $css = [];
        foreach ($photos as $photo) {
            [$markup, $id, $surface] = $photo;
            if (!isset($products[$id])) {
                continue;
            }
            $context['surface'] = $surface;
            $labels = $this->engine->decide($prepared, $products[$id], $context, false)['labels'];
            foreach ($labels as $label) {
                if ($label['position'] === 'price') {
                    $prices[$id][] = $this->caption->render($label, false, $css);
                } elseif (!empty($photo[4]) && str_contains($label['position'], '-')
                    && mb_strlen($label['text']) <= 42) {
                    $overlays[$markup] = substr($markup, 0, -strlen($photo[4]))
                        . $this->caption->render($label, true, $css) . $photo[4]
                        . '<span class="kpl-visually-hidden" dir="auto">'
                        . $this->escaper->escapeHtml($label['text']) . '</span>';
                } else {
                    return null;
                }
            }
        }
        if ($prices) {
            preg_match_all(self::PRICE, $html, $matches);
            $counts = array_count_values($matches[1]);
            foreach ($prices as $id => $slots) {
                if (($counts[$id] ?? 0) !== 1 || count($slots) !== 1) {
                    return null;
                }
            }
            $html = preg_replace_callback(self::PRICE, static function ($match) use (&$prices) {
                $id = $match[1];
                if (empty($prices[$id])) {
                    return '';
                }
                $slot = array_shift($prices[$id]);
                if (!$prices[$id]) {
                    unset($prices[$id]);
                }
                return $slot;
            }, $html);
            if ($prices || $html === null) {
                return null;
            }
        }
        // Include negative matches. Assigning a product to the category can turn a blank slot into a badge.
        $loader->watch(array_keys($ids), array_keys($categories));
        return $this->finish(strtr($html, $overlays), $css);
    }

    public static function shareable(array $rule): bool
    {
        return in_array($rule['recipe'], ['manual', 'collection', 'spotlight'], true)
            && !$rule['groups'] && !$rule['conditions'] && !$rule['start'] && !$rule['end']
            && $rule['url'] === '' && $rule['detail'] === '' && $rule['image'] === ''
            && !array_filter(array_column($rule['translations'], 'detail'), 'strlen')
            && !array_intersect(Engine::QUOTE_SURFACES, $rule['surfaces']);
    }

    private function finish(string $html, array $rules): string
    {
        $start = strpos($html, self::START);
        $end = strpos($html, self::END);
        if ($start === false || $end === false || $start >= $end) {
            return $html;
        }
        $css = '';
        foreach ($rules as $selector => $properties) {
            $css .= $selector . '{' . $properties . '}';
        }
        $html = substr_replace($html, $css ? $this->renderer->renderTag('style', [], $css, false) : '',
            $start, $end + strlen(self::END) - $start);
        $html = str_replace('hidden data-kramkit-label-product=', 'hidden data-kramkit-static="1" data-kramkit-label-product=', $html);
        return preg_replace(self::PRICE, '', $html) ?? $html;
    }
}
