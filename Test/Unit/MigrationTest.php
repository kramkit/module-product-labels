<?php
declare(strict_types=1);

namespace KramKit\ProductLabels\Test\Unit;

use KramKit\ProductLabels\Model\Migration;
use KramKit\ProductLabels\Model\Transfer;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;

class MigrationTest extends TestCase
{
    public function testCustomHeadingsMergeOnlySelectedCampaignsAndValidateTheEmittedDocument(): void
    {
        $draft = ['name' => 'Sélection été', 'stores' => [4], 'groups' => [0], 'categories' => [6],
            'skus' => ['A', 'B', 'KEEP'], 'exclude' => ['Å-1', 'STALE']];
        $transfer = $this->createMock(Transfer::class);
        $transfer->method('export')->willReturn($this->export($draft));
        $expected = ['schema' => 1, 'campaigns' => [
            ['external_key' => 'summer', 'data' => array_replace($draft, [
                'skus' => ['B', 'KEEP', 'Å-1', 'COMMA,SKU'], 'exclude' => ['A'],
            ])],
        ]];
        $transfer->expects(self::once())->method('import')->with(
            self::callback(static fn (string $json): bool => json_decode($json, true, 64, JSON_THROW_ON_ERROR) === $expected),
            false,
            'CLI migration'
        )->willReturn(['count' => 1]);
        $csv = "\xef\xbb\xbf" . "Campaña,Article,Opération,Notes\r\n"
            . "summer,Å-1,assign,Text\r\nsummer,A,exclude,Text\r\nsummer,STALE,remove,Text\r\n"
            . "summer,\"COMMA,SKU\",assign,\"Mention \"\"blue\"\", or green\"\r\n";
        $output = (new Migration($transfer))->convert($csv, 'Campaña', 'Article', 'Opération');
        self::assertSame($expected, json_decode($output, true, 64, JSON_THROW_ON_ERROR));
    }

    public function testExplicitAssignmentModePreservesOrderAndMovesFormerExclusions(): void
    {
        $draft = ['skus' => ['A', 'B'], 'exclude' => ['NEW', 'KEEP']];
        $transfer = $this->createStub(Transfer::class);
        $transfer->method('export')->willReturn($this->export($draft));
        $transfer->method('import')->willReturn([]);
        $result = (new Migration($transfer))->convert("Key,Article\nsummer,A\nsummer,NEW\n", 'Key', 'Article', null);
        $data = json_decode($result, true, 64, JSON_THROW_ON_ERROR)['campaigns'][0]['data'];
        self::assertSame(['A', 'B', 'NEW'], $data['skus']);
        self::assertSame(['KEEP'], $data['exclude']);
    }

    public function testInvalidMappingsNeverReachTransferValidation(): void
    {
        $transfer = $this->createMock(Transfer::class);
        $transfer->method('export')->willReturn($this->export(['skus' => [], 'exclude' => []]));
        $transfer->expects(self::never())->method('import');
        $migration = new Migration($transfer);
        foreach ([
            "Key,SKU,SKU\nsummer,ONE,assign",
            "Key,SKU,Action\nmissing,ONE,assign",
            "Key,SKU,Action\nsummer,ONE,assign\nsummer,ONE,exclude",
            "Key,SKU,Action\nsummer,\"unclosed,assign",
            "Key,SKU,Action\nsummer,\"=1+1\",assign",
            "Key,SKU,Action\nsummer,ONE,rename",
            "Key,SKU,Action\nsummer,\"\tONE\",assign",
            "Key,SKU,Action\nsummer,ONE,assign\n\n",
        ] as $csv) {
            try {
                $migration->convert($csv, 'Key', 'SKU', 'Action');
                self::fail('Accepted invalid migration rows.');
            } catch (LocalizedException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }
    }

    private function export(array $draft): string
    {
        return json_encode(['schema' => 1, 'campaigns' => [
            ['external_key' => 'summer', 'data' => $draft],
            ['external_key' => 'unrelated', 'data' => ['skus' => ['UNRELATED'], 'exclude' => []]],
        ]], JSON_THROW_ON_ERROR);
    }
}
