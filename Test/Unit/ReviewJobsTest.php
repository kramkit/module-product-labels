<?php
declare(strict_types=1);

namespace KramKit\ProductLabels\Test\Unit;

use KramKit\ProductLabels\Model\Review;
use KramKit\ProductLabels\Model\ReviewJobs;
use KramKit\ProductLabels\Model\Storage\Access;
use KramKit\ProductLabels\Model\Storage\Records;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Exception\AuthorizationException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Lock\LockManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class ReviewJobsTest extends TestCase
{
    private const JOB = 'c1c2c3c4c5c6c7c8c9dadbdcdddedfee';

    public function testReportPageChecksActorAndScopeAndPreservesTotals(): void
    {
        $db = $this->createMock(AdapterInterface::class);
        $matching = [];
        $scope = $this->createMock(Access::class);
        $scope->expects(self::once())->method('check')->with([1, 3, 2]);
        $records = $this->createMock(Records::class);
        $records->expects(self::once())->method('get')->with(7)->willReturn(['version' => 4]);

        $db->expects(self::exactly(2))->method('select')->willReturn($this->select($matching));
        $db->expects(self::once())->method('fetchRow')->willReturn($this->job('complete') + [
            'summary' => json_encode(['total' => 49, 'shown' => 43, 'checked_at' => gmdate(DATE_ATOM)], JSON_THROW_ON_ERROR)
        ]);
        $db->expects(self::once())->method('fetchCol')->willReturn(['{"sku":"PINE-25"}']);

        $jobs = $this->jobs($db, $scope, $records);
        $page = $jobs->status('admin-8', 7, self::JOB, 24);

        self::assertSame('admin-8', $matching['actor = ?']);
        self::assertSame(7, $matching['campaign_id = ?']);
        self::assertSame(self::JOB, $matching['job_id = ?']);
        self::assertSame(24, $matching['sequence >= ?']);
        self::assertSame(24, $page['offset']);
        self::assertSame(49, $page['total']);
        self::assertSame(43, $page['shown']);
        self::assertSame([['sku' => 'PINE-25']], $page['rows']);
        self::assertTrue($page['truncated']);
    }

    public function testUnknownOrForeignJobDoesNotReadReportRows(): void
    {
        $db = $this->createMock(AdapterInterface::class);
        $matching = [];
        $db->expects(self::once())->method('select')->willReturn($this->select($matching));
        $db->expects(self::once())->method('fetchRow')->willReturn(false);
        $db->expects(self::never())->method('fetchCol');

        try {
            $this->jobs($db)->status('admin-9', 7, self::JOB, 0);
            self::fail('A report became available to a different operator.');
        } catch (NoSuchEntityException) {
            self::assertSame('admin-9', $matching['actor = ?']);
            self::assertArrayHasKey('expires_at > ?', $matching);
        }
    }

    public function testFocusedReportPagesAcrossAllStoredRowsAndKeepsComparisonTotals(): void
    {
        $db = $this->createMock(AdapterInterface::class);
        $matching = [];
        $db->expects(self::exactly(2))->method('select')->willReturn($this->select($matching));
        $db->expects(self::once())->method('fetchRow')->willReturn($this->job('complete') + [
            'summary' => json_encode(['total' => 150, 'shown' => 70, 'checked_at' => gmdate(DATE_ATOM)], JSON_THROW_ON_ERROR),
        ]);
        $db->expects(self::once())->method('fetchOne')->willReturn('25');
        $db->expects(self::once())->method('fetchCol')->willReturn(['{"sku":"LIME-25","status":"suppressed"}']);
        $records = $this->createStub(Records::class);
        $records->method('get')->willReturn(['version' => 4]);

        $page = $this->jobs($db, records: $records)->status('admin-8', 7, self::JOB, 24, [
            'status' => 'suppressed', 'reason' => 'family', 'change' => ['unexpected'], 'unknown' => 'ignored',
        ]);

        self::assertSame('suppressed', $matching["JSON_UNQUOTE(JSON_EXTRACT(payload, '$.status')) = ?"]);
        self::assertSame('family', $matching["JSON_UNQUOTE(JSON_EXTRACT(payload, '$.reason')) = ?"]);
        self::assertArrayNotHasKey("JSON_UNQUOTE(JSON_EXTRACT(payload, '$.change')) = ?", $matching);
        self::assertArrayNotHasKey('sequence >= ?', $matching);
        self::assertSame(25, $page['filtered_total']);
        self::assertSame(150, $page['total']);
        self::assertSame(70, $page['shown']);
        self::assertFalse($page['truncated']);
    }

    public function testScopeRestrictionIsCheckedBeforeLoadingReportRows(): void
    {
        $db = $this->createMock(AdapterInterface::class);
        $matching = [];
        $db->expects(self::once())->method('select')->willReturn($this->select($matching));
        $db->expects(self::once())->method('fetchRow')->willReturn($this->job('complete'));
        $db->expects(self::never())->method('fetchCol');

        $scope = $this->createMock(Access::class);
        $scope->expects(self::once())->method('check')->willThrowException(new AuthorizationException(__('Restricted store.')));
        $this->expectException(AuthorizationException::class);
        $this->jobs($db, $scope)->status('admin-8', 7, self::JOB, 0);
    }

    public function testInterruptedThirdAttemptIsMarkedFailed(): void
    {
        $db = $this->createMock(AdapterInterface::class);
        $matching = [];
        $db->expects(self::exactly(2))->method('select')->willReturn($this->select($matching));
        $db->expects(self::once())->method('fetchCol')->willReturn([]);
        $job = array_replace($this->job('running'), ['attempts' => 3]);
        $db->expects(self::once())->method('fetchRow')->willReturn($job);
        $db->expects(self::once())->method('update')->willReturnCallback(
            static function (string $table, array $changes, array $where): int {
                self::assertSame('kramkit_label_review_job', $table);
                self::assertSame('failed', $changes['status']);
                self::assertNull($changes['draft']);
                self::assertSame(self::JOB, $where['job_id = ?']);
                return 1;
            }
        );
        $lock = $this->createMock(LockManagerInterface::class);
        $lock->expects(self::once())->method('lock')->with('kramkit_productlabels_review_worker', 0)->willReturn(true);
        $lock->expects(self::once())->method('unlock')->with('kramkit_productlabels_review_worker')->willReturn(true);

        $this->jobs($db, lock: $lock)->runNext();
    }

    private function job(string $status): array
    {
        return [
            'job_id' => self::JOB, 'status' => $status, 'campaign_id' => 7, 'campaign_version' => 4,
            'created_at' => gmdate('Y-m-d H:i:s'), 'attempts' => 1, 'scanned' => 32, 'workload' => 501,
            'context' => '{"store":2}', 'stores' => '[1,3]'
        ];
    }

    private function select(array &$matching): Select
    {
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('reset')->willReturnSelf();
        $select->method('columns')->willReturnSelf();
        $select->method('order')->willReturnSelf();
        $select->method('limit')->willReturnSelf();
        $select->method('where')->willReturnCallback(static function ($condition, $value) use (&$matching, $select) {
            $matching[$condition] = $value;
            return $select;
        });
        return $select;
    }

    private function jobs(
        AdapterInterface $db,
        ?Access $scope = null,
        ?Records $records = null,
        ?LockManagerInterface $lock = null
    ): ReviewJobs {
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($db);
        $resource->method('getTableName')->willReturnArgument(0);
        return new ReviewJobs(
            $resource,
            $this->createStub(Review::class),
            $scope ?? $this->createStub(Access::class),
            $records ?? $this->createStub(Records::class),
            $lock ?? $this->createStub(LockManagerInterface::class),
            new NullLogger()
        );
    }
}
