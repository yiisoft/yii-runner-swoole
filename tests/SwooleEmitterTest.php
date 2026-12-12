<?php

declare(strict_types=1);

namespace Yiisoft\Yii\Runner\Swoole\Tests;

use HttpSoft\Message\Response;
use HttpSoft\Message\StreamFactory;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Swoole\Http\Response as SwooleResponse;
use Yiisoft\Yii\Runner\Swoole\SwooleEmitter;

final class SwooleEmitterTest extends TestCase
{
    public function testInvalidChunkSize(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new SwooleEmitter(0);
    }

    public function testInvalidReasonPhraseIsOmitted(): void
    {
        $outgoing = $this->createMock(SwooleResponse::class);
        $outgoing->expects(self::once())->method('status')->with(200, '');
        (new SwooleEmitter())->emit($outgoing, new Response(200, reasonPhrase: "OK\r\nInvalid"));
    }

    public function testLargeBodyIsSentInChunks(): void
    {
        $content = str_repeat('a', 1_048_577);
        $body = (new StreamFactory())->createStream($content);
        $outgoing = $this->createMock(SwooleResponse::class);
        $received = '';
        $outgoing->expects(self::exactly(3))->method('write')->willReturnCallback(
            static function (string $chunk) use (&$received): bool {
                $received .= $chunk;
                return true;
            },
        );
        $outgoing->expects(self::once())->method('end')->with(null);
        (new SwooleEmitter(524_288))->emit($outgoing, new Response(200, [], $body));
        self::assertSame($content, $received);
    }
}
