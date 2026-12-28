<?php
declare(strict_types=1);

namespace KramKit\ProductLabels\Model;

use KramKit\ProductLabels\Model\Storage\Access;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\DuplicateException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;

class BrandPalette
{
    private const TABLE = 'kramkit_label_swatch';

    public function __construct(
        private readonly ResourceConnection $db,
        private readonly Access $access,
        private readonly StoreManagerInterface $stores
    ) {
    }

    /** A slot has its own revision counter. Saving never mutates a campaign or an older color pair. */
    public function versions(int $store, int $slot): array
    {
        if ($store < 1 || $slot < 1 || $slot > 6) {
            throw new LocalizedException(__('Choose a store view and a color pair.'));
        }
        $this->access->check([$store]);
        $this->stores->getStore($store);
        $connection = $this->db->getConnection();
        return $connection->fetchAll($connection->select()
            ->from($this->db->getTableName(self::TABLE), ['name', 'revision', 'color', 'foreground', 'created_at'])
            ->where('store_id = ?', $store)->where('slot = ?', $slot)->order('revision DESC')->limit(10));
    }

    public function append(int $store, int $slot, array $input, string $actor): array
    {
        $history = $this->versions($store, $slot);
        $revision = (int)($history[0]['revision'] ?? 0);
        if (!is_string($input['revision'] ?? null) || (string)$revision !== $input['revision']) {
            throw new LocalizedException(__('This pair changed. Reload the palette before saving.'));
        }
        $pair = self::pair($input);
        if ($history && !array_diff_assoc($pair, $history[0])) {
            return $history;
        }
        try {
            $this->db->getConnection()->insert($this->db->getTableName(self::TABLE), $pair + [
                'store_id' => $store, 'slot' => $slot, 'revision' => $revision + 1,
                'author' => $actor, 'created_at' => gmdate('Y-m-d H:i:s'),
            ]);
        } catch (DuplicateException) {
            throw new LocalizedException(__('This pair changed. Reload the palette before saving.'));
        }
        return $this->versions($store, $slot);
    }

    public static function pair(array $input): array
    {
        $name = is_string($input['name'] ?? null) ? trim($input['name']) : '';
        if (!preg_match('/\A[^\p{C}<>]{1,40}\z/u', $name)) {
            throw new LocalizedException(__('Enter a pair name of up to 40 characters.'));
        }
        $pair = ['name' => $name];
        foreach (['color', 'foreground'] as $key) {
            if (!is_string($input[$key] ?? null) || !preg_match('/\A#[\da-fA-F]{6}\z/', $input[$key])) {
                throw new LocalizedException(__('Enter both colors as six-digit hexadecimal values.'));
            }
            $pair[$key] = strtolower($input[$key]);
        }
        return $pair;
    }
}
