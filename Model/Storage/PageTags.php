<?php
declare(strict_types=1);

namespace KramKit\ProductLabels\Model\Storage;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DataObject\IdentityInterface;
use Magento\Framework\Event\ManagerInterface;
use Psr\Log\LoggerInterface;

class PageTags
{
    public function __construct(
        private readonly ManagerInterface $events,
        private readonly LoggerInterface $logger,
        private readonly ResourceConnection $resource,
        private readonly VarnishPurgeStatus $varnish
    ) {
    }

    public static function tag(int $store): string
    {
        return 'kpl_store_' . $store;
    }

    /** Queue the second sweep within the publication transaction, including when the worker exits before dispatch. */
    public function schedule(array $stores): void
    {
        $stores = array_unique(array_map('intval', $stores));
        if (!$stores) {
            return;
        }
        sort($stores);
        $at = gmdate('Y-m-d H:i:s', time() + 15);
        $this->resource->getConnection()->insertOnDuplicate(
            $this->resource->getTableName('kramkit_label_page_refresh'),
            array_map(static fn ($id) => ['store_id' => $id, 'refresh_at' => $at], $stores),
            ['refresh_at']
        );
    }

    public function sweep(): void
    {
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName('kramkit_label_page_refresh');
        $now = gmdate('Y-m-d H:i:s');
        $stores = $db->fetchCol($db->select()->from($table, 'store_id')->where('refresh_at <= ?', $now)->limit(100));
        if ($stores && $this->invalidate($stores)) {
            // A newer publication can have rescheduled the store while the proxy was being purged.
            $db->delete($table, ['store_id IN (?)' => $stores, 'refresh_at <= ?' => $now]);
        }
    }

    /** Called only after publication completes. Never roll back a durable change on a proxy failure. */
    public function invalidate(array $stores): bool
    {
        if (!$stores || $this->resource->getConnection()->getTransactionLevel()) {
            return false;
        }
        try {
            $tags = array_map(self::tag(...), array_unique(array_map('intval', $stores)));
            $identity = new class ($tags) implements IdentityInterface {
                public function __construct(private readonly array $tags)
                {
                }

                public function getIdentities(): array
                {
                    return $this->tags;
                }
            };
            return $this->varnish->track($tags, function () use ($identity): void {
                $this->events->dispatch('clean_cache_by_tags', ['object' => $identity]);
            });
        } catch (\Throwable $exception) {
            $this->logger->error('Product Labels page refresh failed. Purge the affected store pages.', [
                'exception' => $exception, 'stores' => $stores
            ]);
            return false;
        }
    }
}
