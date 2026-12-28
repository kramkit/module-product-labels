<?php
declare(strict_types=1);

namespace KramKit\ProductLabels\Plugin;

use Magento\Framework\View\Element\Template;

/** Hyvä reuses the same cached list item inside native widgets and product sliders. */
class SurfaceMarker
{
    public function afterToHtml(Template $subject, string $html): string
    {
        if (!str_contains($html, 'data-kramkit-label-surface="list"')) {
            return $html;
        }
        $template = $subject->getTemplate();
        if (str_ends_with((string)$template, 'product/slider/product-slider.phtml')) {
            $type = $subject->getData('type');
            $surface = in_array($type, ['related', 'upsell', 'crosssell'], true) ? $type : 'widget';
        } elseif (str_contains((string)$template, '::product/widget/')) {
            $surface = 'widget';
        } else {
            return $html;
        }

        return str_replace('data-kramkit-label-surface="list"', 'data-kramkit-label-surface="' . $surface . '"', $html);
    }
}
