<?php
declare(strict_types=1);

namespace KramKit\ProductLabels\Test\Unit;

use KramKit\ProductLabels\Model\Decision\AttributeCatalog;
use KramKit\ProductLabels\Model\Decision\Conditions;
use KramKit\ProductLabels\Model\Validator;
use KramKit\ProductLabels\Ui\CampaignForm;
use KramKit\ProductLabels\Ui\LocalTime;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;

class AdminCampaignFormTest extends TestCase
{
    public function testSummerClockGapIsRejected(): void
    {
        $time = new LocalTime();
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('does not exist');
        $time->parse('2026-03-08T02:30', $time->zone('America/New_York'), '', 'Start');
    }

    public function testAmbiguousClockTimeRequiresExplicitOffset(): void
    {
        $time = new LocalTime();
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('-04:00 or -05:00');
        $time->parse('2026-11-01T01:30', $time->zone('America/New_York'), '', 'Start');
    }

    public function testPersistedDraftRoundTripsThroughReviewForm(): void
    {
        $timezone = 'America/New_York';
        $time = new LocalTime();
        $date = '2026-11-01T01:30:43';
        $earlier = $time->parse($date, $time->zone($timezone), '-04:00', 'Start');
        $later = $time->parse($date, $time->zone($timezone), '-05:00', 'End');
        self::assertSame(3600, $later - $earlier);

        $conditions = new Conditions();
        $attributes = $this->createStub(AttributeCatalog::class);
        $validator = new Validator($conditions, $attributes);
        $draft = $validator->normalize([
            'name' => 'Autumn collection',
            'recipe' => 'manual', 'border' => 3, 'scale' => 120,
            'overrides' => ['list' => ['style' => 'compact', 'scale' => 95, 'color' => '#001122']],
            'text' => 'Sélection d’automne',
            'short_text' => 'Autumn',
            'stores' => [1, 2],
            'groups' => [0],
            'skus' => ['PINE-1', 'OAK-2'],
            'exclude' => ['MAPLE-6'],
            'categories' => [12, 24],
            'timezone' => $timezone,
            'start' => $earlier,
            'end' => $later,
            'conditions' => ['all' => [['field' => 'sku', 'op' => 'in', 'value' => ['PINE-1', 'OAK-2']]]],
            'translations' => [2 => ['text' => 'Herbstkollektion']],
        ]);
        $form = new CampaignForm($time);
        $fields = $form->fields($draft);
        self::assertSame($date, $fields['start_local']);
        self::assertSame('-04:00', $fields['start_offset']);
        self::assertSame($date, $fields['end_local']);
        self::assertSame('-05:00', $fields['end_offset']);

        // PHP receives numeric option values as strings from the Admin form.
        foreach (['stores', 'groups'] as $key) {
            $fields[$key] = array_map('strval', $fields[$key]);
        }
        self::assertSame($draft, $validator->normalize($form->campaign($form->sanitize($fields))));
    }
}
