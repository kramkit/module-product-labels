<?php
declare(strict_types=1);

namespace KramKit\ProductLabels\Test\Unit;

use KramKit\ProductLabels\Model\BrandPalette;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;

class BrandPaletteTest extends TestCase
{
    public function testColorPairDoesNotAcceptCampaignAttributes(): void
    {
        $pair = BrandPalette::pair(['name' => '  Café  ', 'color' => '#AA018C', 'foreground' => '#FFFFFF',
            'skus' => ['other'], 'store_id' => 3, 'text' => 'untrusted']);
        self::assertSame(['name' => 'Café', 'color' => '#aa018c', 'foreground' => '#ffffff'], $pair);
    }

    public function testRejectsMarkupAndInvalidColors(): void
    {
        foreach ([['name' => '<p>'], ['name' => ''], ['name' => str_repeat('x', 41)], ['color' => '#bad'],
            ['foreground' => '#000000;'], ['foreground' => []]] as $invalid) {
            try {
                BrandPalette::pair($invalid + ['name' => 'Main', 'color' => '#000000', 'foreground' => '#ffffff']);
                self::fail('Invalid color pair was accepted.');
            } catch (LocalizedException $e) {
                self::assertNotEmpty($e->getMessage());
            }
        }
    }
}
