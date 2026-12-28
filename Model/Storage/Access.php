<?php

declare(strict_types=1);

namespace KramKit\ProductLabels\Model\Storage;

use KramKit\ProductLabels\Model\Config;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\AuthorizationException;

class Access
{
    public function __construct(
        private readonly Config $config,
        private readonly UserContextInterface $user,
        private readonly ResourceConnection $db
    ) {
    }

    public function allows(array $stores): bool
    {
        $raw = $this->config->restrictions();
        if ($raw === '') {
            return true;
        }
        $rules = json_decode($raw, true);
        if (!is_array($rules)) {
            return false;
        }
        $type = $this->user->getUserType();
        if ($type != UserContextInterface::USER_TYPE_ADMIN && $type != UserContextInterface::USER_TYPE_INTEGRATION) {
            return PHP_SAPI === 'cli';
        }
        $connection = $this->db->getConnection();
        $role = $connection->fetchRow(
            $connection->select()->from($this->db->getTableName('authorization_role'), ['role_id', 'parent_id'])
                ->where('user_id = ?', (int)$this->user->getUserId())->where('user_type = ?', (int)$type)
                ->where('role_type = ?', 'U')
        );
        if (!$role) {
            return false;
        }
        $key = $role['parent_id'] ?: $role['role_id'];
        return !array_key_exists($key, $rules)
            || (is_array($rules[$key]) && !array_diff($stores, array_map('intval', $rules[$key])));
    }

    public function check(array $stores): void
    {
        if (!$this->allows($stores)) {
            throw new AuthorizationException(__('This action includes a restricted store view.'));
        }
    }
}
