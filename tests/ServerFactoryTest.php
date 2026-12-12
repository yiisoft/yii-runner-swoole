<?php

declare(strict_types=1);

namespace Yiisoft\Yii\Runner\Swoole\Tests;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Yiisoft\Yii\Runner\Swoole\Internal\ServerFactory;

final class ServerFactoryTest extends TestCase
{
    public function testMissingExtension(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The Swoole extension is required.');
        new ServerFactory(false);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testHttp1IsSupportedByDefaultOnOlderVersions(): void
    {
        $server = (new ServerFactory('6.2.3'))->create('127.0.0.1', 0, [], null);
        self::assertSame('127.0.0.1', $server->host);
        self::assertGreaterThan(0, $server->port);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testUnsupportedHttp2ListenerIsRejectedBeforeStartup(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('HTTP/2 requires Swoole 6.3 or later.');
        (new ServerFactory('6.2.3'))->create('127.0.0.1', 0, ['open_http2_protocol' => 1], null);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testHttp2SupportedFromVersion630(): void
    {
        $server = (new ServerFactory('6.3.0'))->create('127.0.0.1', 0, ['open_http2_protocol' => true], null);
        self::assertTrue($server->ports[0]->setting['open_http2_protocol']);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testCoroutinesAreDisabledEvenWhenRequested(): void
    {
        $server = (new ServerFactory('6.3.0'))->create('127.0.0.1', 0, ['enable_coroutine' => true], null);
        self::assertFalse($server->setting['enable_coroutine']);
    }
}
