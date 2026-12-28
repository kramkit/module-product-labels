<?php
declare(strict_types=1);

namespace KramKit\ProductLabels\Model\Storefront;

use Magento\Framework\App\CacheInterface;
use Magento\Framework\Lock\LockManagerInterface;

/** A short-lived capability for one public product's already computed guest presentation. */
class ThemeTicket
{
    private const TTL = 90;

    public function __construct(private readonly CacheInterface $cache, private readonly LockManagerInterface $locks)
    {
    }

    public function issue(int $store, int $product, array $labels, string $surface = 'product'): string
    {
        $token = bin2hex(random_bytes(32));
        $document = ['store' => $store, 'product' => $product, 'labels' => $labels, 'surface' => $surface, 'expires' => time() + self::TTL];
        if (!$this->cache->save(json_encode($document, JSON_THROW_ON_ERROR), $this->key($token), [], self::TTL)) {
            throw new \Magento\Framework\Exception\LocalizedException(__('Preview storage is unavailable.'));
        }
        return $token;
    }

    public function consume(string $token, int $store, int $product, string $surface = 'product'): ?array
    {
        if (!preg_match('/\A[0-9a-f]{64}\z/D', $token)) {
            return null;
        }
        $key = $this->key($token);
        if (!$this->locks->lock($key, 0)) {
            return null;
        }
        try {
            $document = json_decode((string)$this->cache->load($key), true);
            if (!$document || $document['store'] !== $store || $document['product'] !== $product
                || ($document['surface'] ?? 'product') !== $surface
                || $document['expires'] <= time() || !$this->cache->remove($key)
            ) {
                return null;
            }
            return ['labels' => $document['labels'], 'remaining' => $document['expires'] - time()];
        } finally {
            $this->locks->unlock($key);
        }
    }

    private function key(string $token): string
    {
        return 'KPL_PREVIEW_' . substr(hash('sha256', $token), 0, 40);
    }
}
