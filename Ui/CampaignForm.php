<?php
declare(strict_types=1);

namespace KramKit\ProductLabels\Ui;

use Magento\Framework\Exception\LocalizedException;

class CampaignForm
{
    public const PERSIST_KEY = 'kramkit_productlabels_draft';

    public function __construct(private readonly LocalTime $time)
    {
    }

    public function defaults(): array
    {
        return [
            'name' => '', 'recipe' => 'sale', 'text' => '{percent}% off', 'short_text' => '',
            'detail' => '', 'url' => '', 'image' => '', 'family' => 'offer', 'priority' => '20',
            'style' => 'pill', 'color' => '#006347', 'foreground' => '#ffffff', 'position' => 'price',
            'surfaces' => ['list', 'product'], 'stores' => [], 'groups' => [], 'timezone' => 'UTC',
            'start_local' => '', 'end_local' => '', 'start_offset' => '', 'end_offset' => '',
            'all_products' => false, 'confirmed' => false, 'skus' => '', 'exclude' => '', 'categories' => '',
            'signal_window' => 'default', 'minimum' => '20', 'threshold' => '5', 'conditions' => '', 'translations' => [],
            'variant' => 'auto', 'scale' => '100', 'border' => '-1', 'radius' => '-1', 'inset' => '4',
            'overrides' => [],
        ];
    }

    public function fields(array $campaign): array
    {
        $defaults = $this->defaults();
        $fields = array_replace($defaults, array_intersect_key($campaign, $defaults));
        foreach (['skus', 'exclude', 'categories'] as $key) {
            $fields[$key] = implode("\n", (array) $fields[$key]);
        }
        if (is_array($fields['conditions'])) {
            $fields['conditions'] = $fields['conditions'] === []
                ? '' : json_encode($fields['conditions'], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        }
        foreach ($fields['overrides'] as $surface => $design) {
            $fields['overrides'][$surface] = json_encode($design, JSON_THROW_ON_ERROR);
        }
        foreach (['start', 'end'] as $key) {
            $fields[$key . '_local'] = $this->time->format((int) ($campaign[$key] ?? 0), $fields['timezone'], 'Y-m-d\TH:i:s');
            // Store the unambiguous date without an explicit offset, so changing the date can cross seasons.
            $offset = $this->time->format((int) ($campaign[$key] ?? 0), $fields['timezone'], 'P');
            $fields[$key . '_offset'] = '';
            try {
                $this->time->parse($fields[$key . '_local'], $this->time->zone($fields['timezone']), '', $key);
            } catch (LocalizedException) {
                $fields[$key . '_offset'] = $offset;
            }
        }

        return $fields;
    }

    public function sanitize(array $input): array
    {
        $fields = $this->defaults();
        foreach ($fields as $key => $default) {
            $value = $input[$key] ?? null;
            if (is_array($default)) {
                $fields[$key] = is_array($value) ? $value : [];
            } elseif (is_bool($default)) {
                $fields[$key] = $value === '1';
            } elseif (is_scalar($value)) {
                $fields[$key] = trim((string) $value);
            }
        }

        return $fields;
    }

    public function campaign(array $fields): array
    {
        $zone = $this->time->zone($fields['timezone']);
        $fields['start'] = $this->time->parse($fields['start_local'], $zone, $fields['start_offset'], (string) __('Start'));
        $fields['end'] = $this->time->parse($fields['end_local'], $zone, $fields['end_offset'], (string) __('End'));
        if ($fields['start'] > 0 && $fields['end'] > 0 && $fields['end'] <= $fields['start']) {
            throw new LocalizedException(__('End must be later than start.'));
        }

        unset($fields['start_local'], $fields['end_local'], $fields['start_offset'], $fields['end_offset']);
        foreach (['skus', 'exclude'] as $key) {
            $fields[$key] = $this->lines($fields[$key]);
        }
        $fields['categories'] = $this->integers('Categories', $this->lines($fields['categories']));
        $fields['stores'] = $this->integers('Store views', $fields['stores']);
        $fields['groups'] = $this->integers('Customer groups', $fields['groups']);

        foreach (['scale', 'border', 'radius', 'inset'] as $key) {
            $value = filter_var($fields[$key], FILTER_VALIDATE_INT);
            if ($value === false) {
                throw new LocalizedException(__('The %1 setting must be a whole number.', $key));
            }
            $fields[$key] = $value;
        }
        foreach ($fields['overrides'] as $surface => $json) {
            if ($json === '') {
                unset($fields['overrides'][$surface]);
                continue;
            }
            if (!is_string($json) || strlen($json) > 512 || !is_array($design = json_decode($json, true, 3))) {
                throw new LocalizedException(__('Choose an available saved design.'));
            }
            $fields['overrides'][$surface] = $design;
        }

        $priority = filter_var($fields['priority'], FILTER_VALIDATE_INT);
        if ($priority === false) {
            throw new LocalizedException(__('Priority must be a whole number.'));
        }
        $fields['priority'] = $priority;
        foreach (['minimum', 'threshold'] as $key) {
            if (!is_numeric($fields[$key]) || !is_finite((float) $fields[$key])) {
                throw new LocalizedException(__('%1 must be a number.', $key === 'minimum' ? __('Minimum saving') : __('Threshold')));
            }
            $fields[$key] = (float) $fields[$key];
        }

        try {
            $fields['conditions'] = $fields['conditions'] === ''
                ? [] : json_decode($fields['conditions'], true, 24, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new LocalizedException(__('The advanced conditions must be valid JSON.'));
        }
        if (!is_array($fields['conditions'])) {
            throw new LocalizedException(__('The advanced conditions must contain a rule group.'));
        }
        $fields['translations'] = $this->translations($fields['translations']);
        if ($fields['recipe'] !== 'exclusive') {
            unset($fields['confirmed']);
        }

        return $fields;
    }

    public function lines(string $value): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/\R/', $value) ?: []), 'strlen'));
    }

    public function filters(array $params): array
    {
        $values = [];
        foreach (['q', 'status', 'store', 'mode', 'page', 'month', 'conflict'] as $key) {
            if (isset($params[$key]) && is_scalar($params[$key])) {
                $values[$key] = mb_substr(trim((string) $params[$key]), 0, 150);
            }
        }
        return array_filter($values, static fn (string $value): bool => $value !== '');
    }

    private function integers(string $label, array $values): array
    {
        $result = [];
        foreach ($values as $value) {
            $integer = is_scalar($value) ? filter_var($value, FILTER_VALIDATE_INT) : false;
            if ($integer === false || $integer < 0) {
                throw new LocalizedException(__('%1 must contain valid IDs.', __($label)));
            }
            $result[] = $integer;
        }
        return $result;
    }

    private function translations(array $translations): array
    {
        $result = [];
        foreach ($translations as $store => $copy) {
            if (!is_array($copy) || !ctype_digit((string) $store) || (int) $store < 1) {
                throw new LocalizedException(__('Choose a valid store view for translated copy.'));
            }
            foreach (['text', 'short_text', 'detail'] as $field) {
                if (isset($copy[$field]) && is_string($copy[$field]) && trim($copy[$field]) !== '') {
                    $result[$store][$field] = trim($copy[$field]);
                }
            }
        }
        return $result;
    }
}
