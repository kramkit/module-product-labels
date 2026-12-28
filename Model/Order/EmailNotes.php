<?php

declare(strict_types=1);

namespace KramKit\ProductLabels\Model\Order;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\DuplicateException;

class EmailNotes
{
    private const TABLE = 'kramkit_label_order_email';

    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    public function insert(int $order, int $store, array $notes): void
    {
        try {
            $this->resource->getConnection('sales')->insert(
                $this->resource->getTableName(self::TABLE),
                ['order_id' => $order, 'store_id' => $store, 'notes' => json_encode($notes, JSON_THROW_ON_ERROR)]
            );
        } catch (DuplicateException) {
            // A committed first copy is authoritative.
        }
    }

    public function read(int $order, int $store): array
    {
        if ($order < 1 || $store < 1) {
            return [];
        }
        $connection = $this->resource->getConnection('sales');
        $notes = $connection->fetchOne($connection->select()
            ->from($this->resource->getTableName(self::TABLE), 'notes')
            ->where('order_id = ?', $order)
            ->where('store_id = ?', $store));
        if (!is_string($notes)) {
            return [];
        }
        $decoded = json_decode($notes, true, 5, JSON_THROW_ON_ERROR);
        return is_array($decoded) && array_is_list($decoded) ? array_filter(
            $decoded,
            static fn (mixed $note): bool => is_array($note) && is_string($note['product'] ?? null)
                && is_string($note['text'] ?? null) && $note['text'] !== ''
        ) : [];
    }
}
