<?php

declare(strict_types=1);

namespace KramKit\ProductLabels\Model\Order;

use JsonException;
use KramKit\ProductLabels\Model\Validator;
use Magento\Framework\Exception\LocalizedException;

class EmailRules
{
    public static function parse(string $value, int $store): ?array
    {
        if ($store < 1 || strlen($value) > 32000) {
            return null;
        }
        if (trim($value) === '') {
            return [];
        }
        try {
            $settings = json_decode($value, true, 6, JSON_THROW_ON_ERROR);
            if (!is_array($settings) || count($settings) !== 3 || ($settings['store_id'] ?? null) !== $store
                || ($settings['confirmed_informational'] ?? null) !== true
                || !is_array($settings['rules'] ?? null) || !array_is_list($settings['rules'])
                || count($settings['rules']) > 32
            ) {
                return null;
            }

            $rules = ['guest' => [], 'registered' => []];
            foreach ($settings['rules'] as $rule) {
                if (!is_array($rule) || count($rule) !== 5 || !self::positiveId($rule['campaign_id'] ?? null)
                    || !self::positiveId($rule['revision'] ?? null)
                    || !in_array($rule['audience'] ?? null, ['all', 'guest', 'registered'], true)
                    || !is_array($rule['skus'] ?? null) || !array_is_list($rule['skus'])
                    || !$rule['skus'] || count($rule['skus']) > 32
                ) {
                    return null;
                }
                $text = Validator::plain($rule['text'] ?? null, 'email note', 240, true);
                if (preg_match('~[{}\p{Cf}]|(?:https?://|mailto:|www\.)~iu', $text)) {
                    return null;
                }
                $scopes = $rule['audience'] === 'all' ? ['guest', 'registered'] : [$rule['audience']];
                foreach ($rule['skus'] as $sku) {
                    $sku = Validator::plain($sku, 'email SKU', 64, true);
                    foreach ($scopes as $scope) {
                        if (isset($rules[$scope][$sku])) {
                            return null;
                        }
                        $rules[$scope][$sku] = [
                            'campaign_id' => $rule['campaign_id'], 'revision' => $rule['revision'], 'text' => $text,
                        ];
                    }
                }
            }
            return $rules;
        } catch (JsonException | LocalizedException) {
            return null;
        }
    }

    private static function positiveId(mixed $value): bool
    {
        return is_int($value) && $value > 0 && $value <= 2147483647;
    }
}
