<?php
declare(strict_types=1);

namespace KramKit\ProductLabels\Cron;

use KramKit\ProductLabels\Model\Campaigns;
use KramKit\ProductLabels\Model\Config;
use KramKit\ProductLabels\Model\Decision\SignalMetrics;
use KramKit\ProductLabels\Model\Decision\SignalSnapshot;
use KramKit\ProductLabels\Model\Decision\SignalSources;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

class Signals
{
    public function __construct(
        private readonly StoreManagerInterface $stores,
        private readonly Config $config,
        private readonly Campaigns $campaigns,
        private readonly SignalSources $sources,
        private readonly SignalSnapshot $snapshot,
        private readonly LockManagerInterface $locks,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute(): void
    {
        $requested = $this->requestedSources();
        foreach ($this->stores->getStores() as $store) {
            if (!$store instanceof Store || !$store->isActive() || empty($requested[$store->getId()])
                || !$this->config->enabled((int)$store->getId())
            ) {
                continue;
            }
            $storeId = (int)$store->getId();
            $lock = 'kramkit_label_signals_' . $storeId;
            if (!$this->locks->lock($lock, 0)) {
                continue;
            }
            try {
                $asOf = time();
                $sales = isset($requested[$storeId]['orders']) ? $this->source('orders', $asOf, $store) : null;
                $ratings = isset($requested[$storeId]['reviews']) ? $this->source('reviews', $asOf, $store) : null;
                $this->snapshot->replace($storeId, $asOf, $sales, $ratings);
            } catch (\Throwable $exception) {
                $this->logger->warning('Product Labels could not refresh product signals.', [
                    'store_id' => $storeId, 'exception' => $exception,
                ]);
            } finally {
                $this->locks->unlock($lock);
            }
        }
    }

    private function requestedSources(): array
    {
        $requested = [];
        foreach ($this->campaigns->list() as $record) {
            if ($record['status'] === 'withdrawn') {
                continue;
            }
            $revisions = [$record['draft']];
            if ($record['status'] === 'active' && $record['live']) {
                $revisions[] = $record['live'];
            }
            foreach ($revisions as $campaign) {
                $recipe = $campaign['recipe'];
                if (in_array($recipe, SignalMetrics::RECIPES, true)) {
                    $source = $recipe === 'top_rated' ? 'reviews' : 'orders';
                    foreach ($campaign['stores'] as $storeId) {
                        $requested[$storeId][$source] = true;
                    }
                }
            }
        }
        return $requested;
    }

    private function source(string $source, int $asOf, Store $store): ?array
    {
        try {
            return $source === 'orders' ? $this->sources->orders($store, $asOf) : $this->sources->reviews($store, $asOf);
        } catch (\Throwable $exception) {
            $this->logger->warning('Product Labels could not read signal source data.', [
                'source' => $source, 'store_id' => (int)$store->getId(), 'exception' => $exception,
            ]);
            return null;
        }
    }
}
