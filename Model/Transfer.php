<?php

declare(strict_types=1);

namespace KramKit\ProductLabels\Model;

use KramKit\ProductLabels\Model\Storage\Records;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;

class Transfer
{
    public const MAX_IMPORT_BYTES = 2_097_152;

    public function __construct(
        private readonly Campaigns $campaigns,
        private readonly Records $records,
        private readonly Validator $validator,
        private readonly ResourceConnection $resource
    ) {
    }

    public function export(array $ids = []): string
    {
        $rows = [];
        foreach ($this->campaigns->list() as $row) {
            if ((!$ids && $row['status'] !== 'withdrawn') || in_array($row['id'], $ids, true)) {
                $rows[] = ['external_key' => $row['external_key'], 'data' => $row['draft']];
            }
        }
        if ($ids && count($rows) !== count(array_unique($ids))) {
            throw new LocalizedException(__('One of the requested campaigns is unavailable.'));
        }
        return json_encode(['schema' => 1, 'campaigns' => $rows], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT
            | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public function designPlan(string|int $source, array $targets): string
    {
        if (!$targets || count($targets) > 25) {
            throw new LocalizedException(__('Choose between 1 and 25 target campaigns.'));
        }
        $sourceId = self::designCampaignId($source);
        $targetIds = array_map(self::designCampaignId(...), $targets);
        if (in_array($sourceId, $targetIds, true) || count($targetIds) !== count(array_unique($targetIds))) {
            throw new LocalizedException(__('Choose distinct target campaigns other than the source.'));
        }

        $sourceRecord = $this->campaigns->get($sourceId);
        if ($sourceRecord['status'] === 'withdrawn') {
            throw new LocalizedException(__('Choose an available source campaign.'));
        }
        $design = array_intersect_key($this->validator->normalize($sourceRecord['draft']), array_flip(Validator::DESIGN));
        $rows = [];
        foreach ($targetIds as $id) {
            $target = $this->campaigns->get($id);
            if ($target['status'] === 'withdrawn') {
                throw new LocalizedException(__('Target campaign %1 is withdrawn.', $id));
            }
            $rows[] = ['external_key' => $target['external_key'], 'data' => array_replace($target['draft'], $design)];
        }
        $plan = json_encode(['schema' => 1, 'campaigns' => $rows], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT
            | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->import($plan, false, 'CLI design plan');
        return $plan;
    }

    private static function designCampaignId(mixed $value): int
    {
        if ((!is_string($value) && !is_int($value)) || !preg_match('/\A[1-9][0-9]{0,9}\z/', (string) $value)
            || (int) $value > 4294967295
        ) {
            throw new LocalizedException(__('Enter a valid campaign ID.'));
        }
        return (int) $value;
    }

    public function import(string $content, bool $apply, string $actor, string $expected = ''): array
    {
        if (strlen($content) > self::MAX_IMPORT_BYTES) {
            throw new LocalizedException(__('Upload a file of 2 MB or less.'));
        }
        $content = trim((string)preg_replace('/^\xef\xbb\xbf/', '', $content));
        $existing = array_column($this->campaigns->list(), null, 'external_key');
        $spelling = array_change_key_case($existing, CASE_LOWER);
        $incoming = str_starts_with($content, '{') ? $this->json($content) : $this->csv($content, $existing);
        if (!$incoming || count($incoming) > 500) {
            throw new LocalizedException(__('Provide between 1 and 500 campaigns.'));
        }
        $changes = [];
        $names = [];
        foreach ($incoming as $key => $item) {
            $draft = $this->validator->normalize($item);
            $this->records->checkScope($draft);
            $previous = $existing[$key] ?? null;
            if (!$previous && isset($spelling[strtolower((string)$key)])) {
                throw new LocalizedException(__('Match the capitalization of campaign key %1.', $key));
            }
            $names[] = $draft['name'];
            if ($previous && $previous['status'] !== 'withdrawn' && $previous['draft'] == $draft) {
                continue;
            }
            $changes[] = [$draft, $previous['id'] ?? 0, $previous['version'] ?? 0, $actor, (string)$key];
        }
        $digest = hash('sha256', json_encode($changes, JSON_THROW_ON_ERROR));
        if ($expected !== '' && !hash_equals($expected, $digest)) {
            throw new LocalizedException(__('The proposed import has changed. Validate your file again.'));
        }
        $batch = [];
        if ($apply && $changes) {
            $db = $this->resource->getConnection();
            $db->beginTransaction();
            try {
                foreach ($changes as $args) {
                    $saved = $this->campaigns->save(...$args);
                    $batch[] = ['id' => $saved['id'], 'version' => $saved['version'], 'previous' => $args[2],
                        'withdraw' => !$args[2] || $existing[$args[4]]['status'] === 'withdrawn'];
                }
                $db->commit();
            } catch (\Throwable $e) {
                $db->rollBack();
                throw $e;
            }
        }
        return ['count' => count($changes), 'applied' => $apply, 'names' => $names, 'digest' => $digest,
            'unchanged' => count($incoming) - count($changes), 'batch' => $batch];
    }

    public function undo(array $batch, string $actor): int
    {
        $db = $this->resource->getConnection();
        $db->beginTransaction();
        $count = 0;
        try {
            foreach ($batch as $entry) {
                $id = (int)$entry['id'];
                $record = $this->records->get($id, true);
                if ($record['version'] !== (int)$entry['version'] || $record['version'] !== (int)$entry['previous'] + 1) {
                    throw new LocalizedException(__('A draft in this batch changed. Restore it from campaign history.'));
                }
                if (!empty($entry['withdraw']) || !$entry['previous']) {
                    $this->campaigns->withdrawImport($id, $record['version'], $actor);
                } else {
                    $this->campaigns->action($id, $record['version'], 'restore', $actor, (int)$entry['previous']);
                }
                ++$count;
            }
            $db->commit();
            return $count;
        } catch (\Throwable $error) {
            $db->rollBack();
            throw $error;
        }
    }

    private function json(string $content): array
    {
        try {
            $source = json_decode($content, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new LocalizedException(__('Check the JSON syntax.'));
        }
        if (($source['schema'] ?? null) !== 1 || !is_array($source['campaigns'] ?? null)
            || !array_is_list($source['campaigns']) || array_diff(array_keys($source), ['schema','campaigns'])) {
            throw new LocalizedException(__('Use a Product Labels schema 1 document.'));
        }
        $result = $seen = [];
        foreach ($source['campaigns'] as $i => $row) {
            $key = $row['external_key'] ?? null;
            if (!is_string($key) || !preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9_.-]{0,99}\z/D', $key)
                || isset($seen[strtolower($key)]) || !is_array($row['data'] ?? null) || count($row) !== 2) {
                throw new LocalizedException(__('Campaign %1 requires a unique key and draft data.', $i + 1));
            }
            $seen[strtolower($key)] = true;
            $result[$key] = $row['data'];
        }
        return $result;
    }

    private function csv(string $content, array $existing): array
    {
        $entries = preg_split('/\r\n|\r|\n/', $content);
        $header = str_getcsv((string)array_shift($entries), ',', '"', '');
        if ($header !== ['external_key', 'sku', 'operation'] || count($entries) > 10000) {
            throw new LocalizedException(__('Use external_key,sku,operation with up to 10,000 rows.'));
        }
        $result = $seen = [];
        foreach ($entries as $i => $entry) {
            $fields = str_getcsv($entry, ',', '"', '');
            if (count($fields) !== 3 || in_array(null, $fields, true)) {
                throw new LocalizedException(__('Check the columns on line %1.', $i + 2));
            }
            [$key, $sku, $op] = array_map('trim', $fields);
            if (!isset($existing[$key]) || !in_array($op, ['assign','exclude','remove'], true)
                || isset($seen[$key][$sku]) || $sku === '' || preg_match('/^[=+@-]|[\x00-\x1f]/', $sku)) {
                throw new LocalizedException(__('Check the campaign, SKU or operation on line %1.', $i + 2));
            }
            $seen[$key][$sku] = true;
            $data = $result[$key] ?? $existing[$key]['draft'];
            foreach (['skus' => 'assign', 'exclude' => 'exclude'] as $field => $operation) {
                $data[$field] = array_values(array_diff($data[$field], [$sku]));
                if ($op === $operation) {
                    $data[$field][] = $sku;
                }
            }
            $result[$key] = $data;
        }
        return $result;
    }
}
