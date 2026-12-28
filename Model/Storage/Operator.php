<?php

declare(strict_types=1);

namespace KramKit\ProductLabels\Model\Storage;

use Magento\Authorization\Model\Acl\Loader\RoleFactory as AclRoleLoaderFactory;
use Magento\Authorization\Model\Acl\Loader\RuleFactory as AclRuleLoaderFactory;
use Magento\Authorization\Model\Acl\Role\Group;
use Magento\Authorization\Model\Acl\Role\User;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Config\App\Config\Type\System\Reader as SystemConfigReader;
use Magento\Framework\Acl;
use Magento\Framework\Acl\Data\CacheInterface as AclCacheInterface;
use Magento\Framework\Acl\Loader\ResourceLoader;
use Magento\Framework\Acl\Role\CurrentRoleContext;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Cache\Frontend\Decorator\Bare;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Exception\AuthorizationException;
use Magento\Framework\Module\Manager as ModuleManager;
use Magento\Integration\Model\Integration;

class Operator
{
    private const RESOURCES = [
        'publish' => 'KramKit_ProductLabels::publish',
        'approve' => 'KramKit_ProductLabels::approve',
    ];

    public function __construct(
        private readonly ResourceConnection $db,
        private readonly ModuleManager $modules,
        private readonly SystemConfigReader $config,
        private readonly AclCacheInterface $aclCache,
        private readonly AclRoleLoaderFactory $roles,
        private readonly ResourceLoader $resources,
        private readonly AclRuleLoaderFactory $rules
    ) {
    }

    /** Authorize against current policy and return its second-person approval requirement. */
    public function check(string $actor, string $operation, array $stores): bool
    {
        $resource = self::RESOURCES[$operation] ?? null;
        if ($resource === null || !preg_match('/\A(admin|integration)-([1-9][0-9]*)\z/', $actor, $parts)
            || (string)(int)$parts[2] !== $parts[2]
        ) {
            throw new AuthorizationException(__('The operator is no longer authorized to perform this action.'));
        }

        $id = (int)$parts[2];
        $connection = $this->db->getConnection();
        $role = $parts[1] === 'admin' ? $this->adminRole($connection, $id) : $this->integrationRole($connection, $id);
        if ($role <= 0 || !$this->isAllowed($role, $resource)) {
            throw new AuthorizationException(__('The operator is no longer authorized to perform this action.'));
        }

        $settings = $this->config->read();
        $raw = trim((string)($settings['default']['kramkit_productlabels']['general']['roles'] ?? ''));
        $restrictions = $raw === '' ? [] : json_decode($raw, true);
        if (!is_array($restrictions) || (array_key_exists($role, $restrictions)
            && !$this->coversStores($stores, $restrictions[$role]))
        ) {
            throw new AuthorizationException(__('This action includes a restricted store view.'));
        }
        return !empty($settings['default']['kramkit_productlabels']['general']['approval']);
    }

    private function coversStores(array $stores, mixed $allowed): bool
    {
        if (!is_array($allowed)) {
            return false;
        }
        foreach ($allowed as $store) {
            if (!is_int($store) && !(is_string($store) && ctype_digit($store))) {
                return false;
            }
        }
        return !array_diff($stores, array_map('intval', $allowed));
    }

    private function adminRole(AdapterInterface $connection, int $id): int
    {
        $roleTable = $this->db->getTableName('authorization_role');
        $now = gmdate('Y-m-d H:i:s');
        $query = $connection->select()->from(['u' => $this->db->getTableName('admin_user')], [])
            ->join(['r' => $roleTable], 'r.user_id = u.user_id', [])
            ->join(['g' => $roleTable], 'g.role_id = r.parent_id', ['role_id'])
            ->where('u.user_id = ?', $id)->where('u.is_active = ?', 1)
            ->where('u.lock_expires IS NULL OR u.lock_expires <= ?', $now)
            ->where('r.user_type = ?', UserContextInterface::USER_TYPE_ADMIN)
            ->where('r.role_type = ?', User::ROLE_TYPE)->where('g.role_type = ?', Group::ROLE_TYPE);
        if ($this->modules->isEnabled('Magento_Security')) {
            $query->joinLeft(['e' => $this->db->getTableName('admin_user_expiration')], 'e.user_id = u.user_id', [])
                ->where('e.expires_at IS NULL OR e.expires_at >= ?', $now);
        }

        return (int)$connection->fetchOne($query);
    }

    private function integrationRole(AdapterInterface $connection, int $id): int
    {
        return (int)$connection->fetchOne($connection->select()
            ->from(['i' => $this->db->getTableName('integration')], [])
            ->join(['r' => $this->db->getTableName('authorization_role')], 'r.user_id = i.integration_id', ['role_id'])
            ->where('i.integration_id = ?', $id)->where('i.status = ?', Integration::STATUS_ACTIVE)
            ->where('i.consumer_id > ?', 0)->where('r.user_type = ?', UserContextInterface::USER_TYPE_INTEGRATION)
            ->where('r.role_type = ?', User::ROLE_TYPE)->where('r.parent_id = ?', 0));
    }

    private function isAllowed(int $role, string $resource): bool
    {
        // A queued write must see current role and rule rows, even if the worker already built an ACL.
        $uncached = new class ($this->aclCache) extends Bare implements AclCacheInterface {
            public function load($identifier)
            {
                return false;
            }

            public function save($data, $identifier, array $tags = [], $lifeTime = null)
            {
                return true;
            }
        };
        $acl = new Acl();
        $this->roles->create(['aclDataCache' => $uncached])->populateAcl($acl);
        $this->resources->populateAcl($acl);
        if (!$acl->hasRole($role) || !$acl->hasResource($resource)) {
            return false;
        }

        $loaderArguments = ['aclDataCache' => $uncached];
        if (class_exists(CurrentRoleContext::class)) {
            $context = new CurrentRoleContext();
            $context->setRoleId($role);
            $loaderArguments['roleContext'] = $context;
        }
        $this->rules->create($loaderArguments)->populateAcl($acl);
        return $acl->isAllowed($role, $resource);
    }
}
