<?php
declare(strict_types=1);

namespace KramKit\ProductLabels\Test\Unit;

use KramKit\ProductLabels\Model\Storage\PageTags;
use KramKit\ProductLabels\Model\Storage\VarnishPurgeStatus;
use Laminas\Http\Client\Adapter\Socket;
use Laminas\Uri\Uri;
use Magento\CacheInvalidate\Model\PurgeCache;
use Magento\CacheInvalidate\Model\SocketFactory;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Cache\InvalidateLogger;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Event\ManagerInterface;
use Magento\PageCache\Model\Cache\Server;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class PageTagsTest extends TestCase
{
    private const STORE_TWO = '((^|,)kpl_store_2(,|$))';
    private const STORE_FOUR = '((^|,)kpl_store_4(,|$))';

    public function testTheScheduledSweepRetriesAFailedVarnishPurge(): void
    {
        $stores = [2, 4];
        $table = 'kramkit_label_page_refresh';
        $query = $this->createStub(Select::class);
        $query->method('from')->willReturnSelf();
        $query->method('where')->willReturnSelf();
        $query->method('limit')->willReturnSelf();
        $db = $this->createMock(AdapterInterface::class);
        $db->method('getTransactionLevel')->willReturn(0);
        $db->method('select')->willReturn($query);
        $db->method('fetchCol')->willReturnCallback(static function () use (&$stores): array {
            return $stores;
        });
        $db->expects(self::once())->method('delete')->with($table, self::callback(static function (array $where): bool {
            return $where['store_id IN (?)'] === [2, 4] && isset($where['refresh_at <= ?']);
        }))->willReturnCallback(static function () use (&$stores): int {
            $stores = [];
            return 2;
        });

        $varnish = new VarnishPurgeStatus();
        $events = $this->createMock(ManagerInterface::class);
        $attempts = 0;
        $events->expects(self::exactly(2))->method('dispatch')->with('clean_cache_by_tags', self::callback(
            static fn (array $data): bool => $data['object']->getIdentities() === ['kpl_store_2', 'kpl_store_4']
        ))->willReturnCallback(function () use ($varnish, &$attempts): void {
            $adapter = $this->createMock(Socket::class);
            $adapter->expects(self::once())->method('setOptions')->with(['timeout' => 10]);
            $adapter->expects(self::exactly(2))->method('write')->with('PURGE');
            $adapter->expects(self::exactly(2))->method('read')->willReturnOnConsecutiveCalls(
                "HTTP/1.1 200 Purged\r\n\r\n",
                ++$attempts === 1 ? "HTTP/1.1 503 Service Unavailable\r\n\r\n" : "HTTP/1.1 204 No Content\r\n\r\n"
            );
            self::assertTrue($this->sendNativePurge(
                $varnish, [self::STORE_TWO, self::STORE_FOUR], $adapter, ['first-cache', 'second-cache']
            ));
        });
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($db);
        $resource->method('getTableName')->willReturn($table);
        $pageTags = new PageTags($events, new NullLogger(), $resource, $varnish);

        $pageTags->sweep();
        self::assertSame([2, 4], $stores);
        $pageTags->sweep();
        self::assertSame([], $stores);
        $pageTags->sweep();
    }

    public function testAPartialConnectionFailureKeepsTheRefreshPending(): void
    {
        $varnish = new VarnishPurgeStatus();
        $adapter = $this->createMock(Socket::class);
        $adapter->expects(self::exactly(2))->method('connect')->willReturnCallback(static function (string $host): void {
            if ($host === 'first-cache') {
                throw new \RuntimeException('Connection refused');
            }
        });
        $adapter->expects(self::once())->method('read')->willReturn("HTTP/1.1 200 Purged\r\n\r\n");

        self::assertFalse($varnish->track(['kpl_store_2'], function () use ($varnish, $adapter): void {
            self::assertTrue($this->sendNativePurge($varnish, self::STORE_TWO, $adapter, ['first-cache', 'second-cache']));
        }));
    }

    public function testAConfiguredEmptyVarnishHostListKeepsTheRefreshPending(): void
    {
        $varnish = new VarnishPurgeStatus();
        $adapter = $this->createMock(Socket::class);
        $adapter->expects(self::never())->method('connect');

        self::assertFalse($varnish->track(['kpl_store_2'], function () use ($varnish, $adapter): void {
            self::assertTrue($this->sendNativePurge($varnish, self::STORE_TWO, $adapter, []));
        }));
    }

    public function testUnrelatedNativePurgesDoNotChangeTheTrackedResult(): void
    {
        $varnish = new VarnishPurgeStatus();
        $adapter = new Socket();
        $factory = new SocketFactory();
        self::assertSame($adapter, $varnish->afterCreate($factory, $adapter));
        self::assertTrue($varnish->track(['kpl_store_2'], static function () use ($varnish): void {
            $adapter = new Socket();
            $factory = new SocketFactory();
            $tags = ['((^|,)kpl_store_21(,|$))', '((^|,)cat_p_2(,|$))'];
            self::assertFalse($varnish->aroundSendPurgeRequest(new \stdClass(), static function (array $patterns) use (
                $varnish, $adapter, $factory, $tags
            ): bool {
                self::assertSame($tags, $patterns);
                self::assertSame($adapter, $varnish->afterCreate($factory, $adapter));
                return false;
            }, $tags));
        }));
    }

    public function testBuiltInPageCacheRemainsSuccessfulWithoutANativeVarnishRequest(): void
    {
        $varnish = new VarnishPurgeStatus();
        self::assertTrue($varnish->track(['kpl_store_2'], static function (): void {
            // Built-in full-page cache has no Varnish purge result to capture.
        }));
    }

    private function sendNativePurge(VarnishPurgeStatus $varnish, array|string $tags, Socket $adapter, array $hosts): bool
    {
        $factory = $this->createStub(SocketFactory::class);
        $factory->method('create')->willReturnCallback(static fn (): Socket => $varnish->afterCreate($factory, $adapter));
        $servers = $this->createStub(Server::class);
        $servers->method('getUris')->willReturn(array_map(
            static fn (string $host): Uri => new Uri('http://' . $host . ':6081/'),
            $hosts
        ));
        $purge = new PurgeCache($servers, $factory, $this->createStub(InvalidateLogger::class));
        return $varnish->aroundSendPurgeRequest($purge, $purge->sendPurgeRequest(...), $tags);
    }
}
