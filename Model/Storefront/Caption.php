<?php
declare(strict_types=1);

namespace KramKit\ProductLabels\Model\Storefront;

use KramKit\ProductLabels\Model\Validator;
use Magento\Framework\Escaper;

/** Only bounded design tokens reach CSS. The merchant's wording is always text. */
class Caption
{
    public function __construct(private readonly Escaper $escaper)
    {
    }

    public function render(array $label, bool $corner, array &$rules): string
    {
        $style = in_array($label['style'], Validator::STYLES, true) ? $label['style'] : 'pill';
        $position = $label['position'];
        $background = $this->color($label['color']);
        $foreground = $this->contrast($background, $this->color($label['foreground']));
        $css = "--kpl-color:$background;--kpl-foreground:$foreground;";
        $scale = max(90, min(150, (int)$label['scale']));
        if ($scale !== 100) {
            $css .= 'font-size:max(13px,' . ($scale * .00875) . 'rem,' . ($scale * .14) . 'px);';
        }
        if ($label['radius'] >= 0) {
            $css .= 'border-radius:' . min(48, (int)$label['radius']) . 'px;';
        }
        if ($label['border'] >= 0) {
            $css .= 'border-color:currentColor;border-width:' . min(6, (int)$label['border']) . 'px;';
        }
        $slot = 'kpl-slot';
        if ($corner && in_array($position, ['top-start', 'top-end', 'bottom-start', 'bottom-end'], true)) {
            $slot .= ' kpl-slot--overlay kpl-slot--' . $position;
            $slot .= str_ends_with($position, '-start') ? ' kpl-slot--start' : ' kpl-slot--end';
            $inset = max(0, min(32, (int)$label['inset']));
            $slot .= ' kpl-inset-' . $inset;
            $rules['.kpl-slot.kpl-inset-' . $inset] = '--kpl-inset:' . $inset . 'px;';
        }
        $class = 'kpl-design-' . substr(hash('sha256', $css), 0, 16);
        $rules['.kpl-badge.' . $class] = $css;
        $short = $label['short_text'] !== '' && $label['short_text'] !== $label['text'];
        $text = '<span dir="auto" class="kpl-badge__text' . ($short ? ' kpl-badge__text--full' : '') . '">'
            . $this->escaper->escapeHtml($label['text']) . '</span>';
        if ($short) {
            $text .= '<span dir="auto" class="kpl-badge__text kpl-badge__text--short">'
                . $this->escaper->escapeHtml($label['short_text']) . '</span>';
        }
        return '<span class="' . $slot . '"' . ($corner ? ' aria-hidden="true"' : '') . '>'
            . '<span class="kpl-badge kpl-badge--' . $style . ' ' . $class . '">' . $text . '</span></span>';
    }

    private function color(string $value): string
    {
        return preg_match('/^#[a-f0-9]{6}$/iD', $value) ? $value : '#005444';
    }

    private function contrast(string $background, string $foreground): string
    {
        $base = $this->luminance($background) + 0.05;
        $ink = $this->luminance($foreground) + 0.05;
        if (max($base, $ink) >= min($base, $ink) * 4.5) {
            return $foreground;
        }
        return $base >= 0.05 * 4.5 ? '#000000' : '#ffffff';
    }

    private function luminance(string $color): float
    {
        $result = 0.0;
        foreach ([0.2126, 0.7152, 0.0722] as $index => $weight) {
            $value = hexdec(substr($color, 1 + 2 * $index, 2)) / 255;
            $result += $weight * ($value <= 0.04045 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4);
        }
        return $result;
    }
}
