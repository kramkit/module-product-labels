<?php

declare(strict_types=1);

namespace KramKit\ProductLabels\Test\Unit;

use KramKit\ProductLabels\Model\Storage\Operator;
use Magento\Authorization\Model\Acl\Loader\Role;
use Magento\Authorization\Model\Acl\Loader\RoleFactory;
use Magento\Authorization\Model\Acl\Loader\Rule;
use Magento\Authorization\Model\Acl\Loader\RuleFactory;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Config\App\Config\Type\System\Reader;
use Magento\Framework\Acl;
use Magento\Framework\Acl\Data\CacheInterface;
use Magento\Framework\Acl\Loader\ResourceLoader;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Exception\AuthorizationException;
use Magento\Framework\Module\Manager;
use PHPUnit\Framework\TestCase;

class OperatorTest extends TestCase
{
    private array $filters = [];
    private int|false $role = 4;
    private string $permission = 'allow';
    private string $restrictions = '';

    public static function setUpBeforeClass(): void
    {
        foreach ([RoleFactory::class, RuleFactory::class] as $factory) {
            if (!class_exists($factory)) {
                class_alias(AclLoaderFactoryStub::class, $factory);
            }
        }
    }

    public function testAdminGroupAndCurrentPublishRulesAreCheckedAgain(): void
    {
        $operator = $this->operator();
        $operator->check('admin-8', 'publish', [1, 2]);
        self::assertSame(8, $this->filters['u.user_id = ?']);
        self::assertSame(1, $this->filters['u.is_active = ?']);
        self::assertArrayHasKey('u.lock_expires IS NULL OR u.lock_expires <= ?', $this->filters);
        self::assertArrayHasKey('e.expires_at IS NULL OR e.expires_at >= ?', $this->filters);
        self::assertSame(UserContextInterface::USER_TYPE_ADMIN, $this->filters['r.user_type = ?']);
        self::assertSame('G', $this->filters['g.role_type = ?']);

        $this->permission = 'deny';
        $this->expectException(AuthorizationException::class);
        $operator->check('admin-8', 'publish', [1, 2]);
    }

    public function testIntegrationApprovalRequiresCurrentActiveIdentityAndStoreAccess(): void
    {
        $this->restrictions = '{"4":["1",2]}';
        $operator = $this->operator();
        $operator->check('integration-3', 'approve', [1, 2]);
        self::assertSame(3, $this->filters['i.integration_id = ?']);
        self::assertSame(1, $this->filters['i.status = ?']);
        self::assertSame(0, $this->filters['i.consumer_id > ?']);
        self::assertSame(UserContextInterface::USER_TYPE_INTEGRATION, $this->filters['r.user_type = ?']);

        $this->restrictions = '{"4":[1]}';
        $this->expectException(AuthorizationException::class);
        $this->expectExceptionMessage('restricted store view');
        $operator->check('integration-3', 'approve', [1, 2]);
    }

    public function testMissingActiveIdentityOrAssignedRoleDeniesAction(): void
    {
        $operator = $this->operator();
        $operator->check('admin-8', 'approve', [1]);
        $this->role = false;

        $this->expectException(AuthorizationException::class);
        $operator->check('admin-8', 'approve', [1]);
    }

    public function testWrongOperationCannotUsePublishOrApprovePermission(): void
    {
        $this->expectException(AuthorizationException::class);
        $this->operator()->check('admin-8', 'edit', [1]);
    }

    public function testPublishPermissionDoesNotAuthorizeApproval(): void
    {
        $this->permission = 'publish';
        $operator = $this->operator();
        $operator->check('admin-8', 'publish', [1]);

        $this->expectException(AuthorizationException::class);
        $operator->check('admin-8', 'approve', [1]);
    }

    public function testUnknownIdentityCannotUseWorkerAuthorization(): void
    {
        $this->expectException(AuthorizationException::class);
        $this->operator()->check('cli', 'publish', [1]);
    }

    private function operator(): Operator
    {
        $connection = $this->createStub(AdapterInterface::class);
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('join')->willReturnSelf();
        $select->method('joinLeft')->willReturnSelf();
        $select->method('where')->willReturnCallback(function (string $condition, mixed $value) use ($select): Select {
            $this->filters[$condition] = $value;
            return $select;
        });
        $connection->method('select')->willReturn($select);
        $connection->method('fetchOne')->willReturnCallback(fn (): int|false => $this->role);
        $db = $this->createStub(ResourceConnection::class);
        $db->method('getConnection')->willReturn($connection);
        $db->method('getTableName')->willReturnArgument(0);
        $modules = $this->createStub(Manager::class);
        $modules->method('isEnabled')->willReturn(true);

        $config = $this->createStub(Reader::class);
        $config->method('read')->willReturnCallback(fn (): array => [
            'default' => ['kramkit_productlabels' => ['general' => ['roles' => $this->restrictions]]],
        ]);
        $cache = $this->createStub(CacheInterface::class);
        $cache->method('load')->willReturn('stale');
        $roles = $this->createStub(Role::class);
        $roles->method('populateAcl')->willReturnCallback(static function (Acl $acl): void {
            $acl->addRole('4');
        });
        $resources = $this->createStub(ResourceLoader::class);
        $resources->method('populateAcl')->willReturnCallback(static function (Acl $acl): void {
            $acl->addResource('KramKit_ProductLabels::labels');
            $acl->addResource('KramKit_ProductLabels::publish', 'KramKit_ProductLabels::labels');
            $acl->addResource('KramKit_ProductLabels::approve', 'KramKit_ProductLabels::labels');
        });
        $rules = $this->createStub(Rule::class);
        $rules->method('populateAcl')->willReturnCallback(fn (Acl $acl) => match ($this->permission) {
            'allow' => $acl->allow('4', 'KramKit_ProductLabels::labels'),
            'publish' => $acl->allow('4', 'KramKit_ProductLabels::publish'),
            'deny' => $acl->deny('4', 'KramKit_ProductLabels::publish'),
        });
        $roleFactory = $this->createStub(RoleFactory::class);
        $roleFactory->method('create')->willReturnCallback(static function (array $data) use ($roles): Role {
            self::assertFalse($data['aclDataCache']->load('roles'));
            return $roles;
        });
        $ruleFactory = $this->createStub(RuleFactory::class);
        $ruleFactory->method('create')->willReturnCallback(static function (array $data) use ($rules): Rule {
            self::assertFalse($data['aclDataCache']->load('rules'));
            return $rules;
        });

        return new Operator($db, $modules, $config, $cache, $roleFactory, $resources, $ruleFactory);
    }
}

/** Stand-in for Magento's generated factory classes when running with the standalone unit bootstrap. */
abstract class AclLoaderFactoryStub
{
    abstract public function create(array $data = []);
}
