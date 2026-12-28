<?php
declare(strict_types=1);

namespace KramKit\ProductLabels\Model\Decision;

use Magento\Framework\App\ResourceConnection;
use Psr\Log\LoggerInterface;

class SignalSnapshot
{
    public const LIFETIME = 5400;

    public function __construct(
        private readonly ResourceConnection $database,
        private readonly LoggerInterface $logger
    ) {
    }

    public function load(int $store, array $ids): array
    {
        if (!$ids) {
            return [];
        }
        try {
            $connection = $this->database->getConnection();
            $now = time();
            $rows = $connection->fetchAll($connection->select()->from(
                ['state' => $this->database->getTableName('kramkit_label_signal_state')],
                ['captured_at', 'sales_ready', 'ratings_ready']
            )->joinLeft(
                ['signal' => $this->database->getTableName('kramkit_label_signal')],
                $connection->quoteInto('signal.store_id = state.store_id AND signal.product_id IN (?)', $ids),
                ['product_id', 'payload']
            )->where('state.store_id = ?', $store)
                ->where('state.captured_at > ?', gmdate('Y-m-d H:i:s', $now - self::LIFETIME))
                ->where('state.captured_at <= ?', gmdate('Y-m-d H:i:s', $now)));
            if (!$rows) {
                return [];
            }
            $state = $rows[0];
            $asOf = (int)strtotime($state['captured_at'] . ' UTC');
            $health = [
                'sales_ready' => (bool)$state['sales_ready'], 'ratings_ready' => (bool)$state['ratings_ready'],
                'signal_until' => $asOf + self::LIFETIME,
            ];
            $products = array_fill_keys($ids, $health);
            foreach ($rows as $row) {
                if ($row['product_id'] !== null) {
                    $metrics = json_decode($row['payload'], true, 8, JSON_THROW_ON_ERROR);
                    if (!is_array($metrics)) {
                        return [];
                    }
                    $products[(int)$row['product_id']] = $health + $metrics;
                }
            }
            return $products;
        } catch (\Throwable $exception) {
            $this->logger->warning('Product Labels could not verify product signals.', ['exception' => $exception]);
            return [];
        }
    }

    public function replace(int $store, int $asOf, ?array $sales, ?array $ratings): void
    {
        $connection = $this->database->getConnection();
        $signalTable = $this->database->getTableName('kramkit_label_signal');
        $stateTable = $this->database->getTableName('kramkit_label_signal_state');
        $salesData = $sales ?? [];
        $ratingData = $ratings ?? [];
        $ids = array_keys($salesData + $ratingData);
        $connection->beginTransaction();
        try {
            $connection->delete($signalTable, ['store_id = ?' => $store]);
            foreach (array_chunk($ids, 200) as $chunk) {
                $rows = [];
                foreach ($chunk as $id) {
                    $rows[] = [
                        'store_id' => $store,
                        'product_id' => $id,
                        'payload' => json_encode(($salesData[$id] ?? []) + ($ratingData[$id] ?? []), JSON_THROW_ON_ERROR),
                    ];
                }
                $connection->insertMultiple($signalTable, $rows);
            }
            $connection->insertOnDuplicate($stateTable, [
                'store_id' => $store,
                'captured_at' => gmdate('Y-m-d H:i:s', $asOf),
                'sales_ready' => (int)($sales !== null),
                'ratings_ready' => (int)($ratings !== null),
            ], ['captured_at', 'sales_ready', 'ratings_ready']);
            $connection->commit();
        } catch (\Throwable $exception) {
            $connection->rollBack();
            throw $exception;
        }
    }
}
