<?php
declare(strict_types=1);

namespace KramKit\ProductLabels\Test\Unit;

use KramKit\ProductLabels\Model\Campaigns;
use KramKit\ProductLabels\Model\Storage\Records;
use KramKit\ProductLabels\Model\Transfer;
use KramKit\ProductLabels\Model\Validator;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;

class DesignPlanTest extends TestCase
{
    public function testPlanPreservesTargetCopyScopeAndOverridesAndUsesReadOnlyValidation(): void
    {
        $design = ['style' => 'outline', 'color' => '#005444', 'foreground' => '#ffffff', 'position' => 'name',
            'scale' => 110, 'border' => 2, 'radius' => 5, 'inset' => 6];
        $source = $design + ['text' => 'Source wording', 'overrides' => ['product' => ['color' => '#222222']]];
        $target = ['name' => 'Target campaign', 'text' => 'Jardin et forêt', 'stores' => [9], 'groups' => [0],
            'surfaces' => ['product'], 'skus' => ['TARGET-01'], 'start' => 30, 'end' => 90, 'style' => 'pill',
            'overrides' => ['product' => ['position' => 'price']], 'translations' => [9 => ['text' => 'Forest']]];
        $row = ['id' => 7, 'external_key' => 'target', 'version' => 1, 'status' => 'active', 'draft' => $target];
        $campaigns = $this->createMock(Campaigns::class);
        $campaigns->method('get')->willReturnMap([[3, ['status' => 'draft', 'draft' => $source]], [7, $row]]);
        $campaigns->method('list')->willReturn([$row]);
        $campaigns->expects(self::never())->method('save');
        $scopes = $this->createMock(Records::class);
        $scopes->expects(self::once())->method('checkScope')->with(array_replace($target, $design));
        $validator = $this->createStub(Validator::class);
        $validator->method('normalize')->willReturnArgument(0);
        $resource = $this->createMock(ResourceConnection::class);
        $resource->expects(self::never())->method('getConnection');

        $transfer = new Transfer($campaigns, $scopes, $validator, $resource);
        self::assertSame(['schema' => 1, 'campaigns' => [['external_key' => 'target',
            'data' => array_replace($target, $design)]]], json_decode($transfer->designPlan('3', ['7']), true));
    }

    public function testInvalidTargetSelectionsAreRejectedBeforeCampaignLookup(): void
    {
        $campaigns = $this->createMock(Campaigns::class);
        $campaigns->expects(self::never())->method('get');
        $transfer = new Transfer($campaigns, $this->createStub(Records::class), $this->createStub(Validator::class),
            $this->createStub(ResourceConnection::class));

        foreach ([[], [3], [7, '7'], ['7oops'], ['4294967296'], range(10, 35)] as $targets) {
            $this->assertPlanRejected($transfer, $targets);
        }
    }

    private function assertPlanRejected(Transfer $transfer, array $targets): void
    {
        try {
            $transfer->designPlan(3, $targets);
            self::fail('An invalid target selection was accepted.');
        } catch (LocalizedException $exception) {
            self::assertNotSame('', $exception->getMessage());
        }
    }
}
