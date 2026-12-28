<?php
declare(strict_types=1);

namespace KramKit\ProductLabels\Model;

use Magento\Framework\Exception\LocalizedException;

class Migration
{
    public const MAX_BYTES = 2097152;
    private const MAX_ROWS = 10000;
    private const CELL = '(?:[^",]*|"(?:[^"]|"")*")';

    public function __construct(private readonly Transfer $transfer)
    {
    }

    public function convert(string $csv, string $keyColumn, string $skuColumn, ?string $operationColumn): string
    {
        if (strlen($csv) > self::MAX_BYTES || !mb_check_encoding($csv, 'UTF-8')) {
            throw new LocalizedException(__('Use a UTF-8 CSV file of 2 MB or less.'));
        }
        $csv = preg_replace('/^\xef\xbb\xbf/', '', $csv);
        $rows = preg_split('/\r\n|\r|\n/', (string)$csv);
        if (end($rows) === '') {
            array_pop($rows);
        }
        if (count($rows) < 2 || count($rows) > self::MAX_ROWS + 1) {
            throw new LocalizedException(__('Provide a CSV header and 1 to 10,000 assignment rows.'));
        }
        $headers = array_map('trim', $this->parse(array_shift($rows), 1));
        $columns = [$keyColumn, $skuColumn];
        if ($operationColumn !== null) {
            $columns[] = $operationColumn;
        }
        if (in_array('', $headers, true) || count($headers) !== count(array_unique($headers))
            || count($columns) !== count(array_unique($columns)) || array_diff($columns, $headers)
        ) {
            throw new LocalizedException(__('Use unique CSV headings and select a different existing heading for each mapped field.'));
        }
        $positions = array_map(static fn (string $column): int => array_search($column, $headers, true), $columns);
        $export = json_decode($this->transfer->export(), true, 64, JSON_THROW_ON_ERROR);
        $existing = array_column($export['campaigns'], 'data', 'external_key');
        $drafts = $seen = [];
        foreach ($rows as $index => $row) {
            $line = $index + 2;
            $fields = $this->parse($row, $line);
            if (count($fields) !== count($headers)) {
                throw new LocalizedException(__('Check the number of columns on CSV line %1.', $line));
            }
            $key = trim($fields[$positions[0]]);
            $rawSku = $fields[$positions[1]];
            $sku = trim($rawSku);
            $op = isset($positions[2]) ? trim($fields[$positions[2]]) : 'assign';
            if (!isset($existing[$key]) || !in_array($op, ['assign', 'exclude', 'remove'], true)
                || $sku === '' || mb_strlen($sku) > 64
                || preg_match('/\A[\s\p{Cf}]*[=+@-]|[\p{Cc}<>]/u', $rawSku)
                || isset($seen[$key][$sku])
            ) {
                throw new LocalizedException(__('Check the campaign key, SKU and operation on CSV line %1.', $line));
            }
            $seen[$key][$sku] = true;
            $draft = $drafts[$key] ?? $existing[$key];
            foreach (['skus' => 'assign', 'exclude' => 'exclude'] as $field => $target) {
                if ($op !== $target) {
                    $draft[$field] = array_values(array_diff($draft[$field], [$sku]));
                } elseif (!in_array($sku, $draft[$field], true)) {
                    $draft[$field][] = $sku;
                }
            }
            $drafts[$key] = $draft;
        }

        $output = [];
        foreach ($drafts as $key => $draft) {
            $output[] = ['external_key' => (string)$key, 'data' => $draft];
        }
        $document = json_encode(['schema' => 1, 'campaigns' => $output], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT
            | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->transfer->import($document, false, 'CLI migration');
        return $document;
    }

    private function parse(string $row, int $line): array
    {
        if ($row === '' || strlen($row) > 32768 || !preg_match('/\A' . self::CELL . '(?:,' . self::CELL . ')*\z/D', $row)) {
            throw new LocalizedException(__('Check CSV quoting or record length on line %1.', $line));
        }
        return str_getcsv($row, ',', '"', '');
    }
}
