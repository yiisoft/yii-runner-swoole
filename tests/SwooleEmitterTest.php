<?php

declare(strict_types=1);

namespace Yiisoft\Yii\Runner\Swoole\Tests;

use HttpSoft\Message\Response;
use HttpSoft\Message\StreamFactory;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\StreamInterface;
use RuntimeException;
use Swoole\Http\Response as SwooleResponse;
use Yiisoft\Yii\Runner\Swoole\SwooleEmitter;

use const STREAM_PF_UNIX;
use const STREAM_SOCK_STREAM;

final class SwooleEmitterTest extends TestCase
{
    public function testInvalidChunkSize(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new SwooleEmitter(0);
    }

    public function testInvalidReasonPhraseIsOmitted(): void
    {
        $outgoing = $this->outgoing();
        $outgoing->expects(self::once())->method('status')->with(200, '');
        (new SwooleEmitter())->emit($outgoing, new Response(200, reasonPhrase: "OK\r\nInvalid"));
    }

    public static function bodylessStatuses(): iterable
    {
        yield [199];
        yield [204];
        yield [205];
        yield [304];
    }

    #[DataProvider('bodylessStatuses')]
    public function testBodylessStatus(int $status): void
    {
        $outgoing = $this->outgoing();
        $outgoing->expects(self::once())->method('status')->with($status);
        $outgoing->expects(self::never())->method('write');
        $outgoing->expects(self::once())->method('end')->with(null);
        $response = new Response($status, [], (new StreamFactory())->createStream('Ignored'));
        (new SwooleEmitter())->emit($outgoing, $response);
    }

    public static function framing(): iterable
    {
        yield 'GET' => [200, false, null];
        yield 'HEAD' => [200, true, '4'];
        yield 'informational' => [199, false, ''];
        yield 'reset content' => [205, false, null];
        yield 'no content' => [204, true, ''];
        yield 'not modified' => [304, false, '4'];
    }

    #[DataProvider('framing')]
    public function testFramingHeaders(int $status, bool $isHead, ?string $length): void
    {
        $outgoing = $this->createMock(SwooleResponse::class);
        $outgoing->method('status')->willReturn(true);
        $headers = [];
        $outgoing->method('header')->willReturnCallback(
            static function (string $name, string|array $value) use (&$headers): bool {
                $headers[$name] = $value;
                return true;
            },
        );
        $response = new Response($status, ['content-Length' => '4', 'TRANSFER-ENCODING' => 'chunked']);
        (new SwooleEmitter())->emit($outgoing, $response, $isHead);
        $expected = $isHead || $status !== 200 ? ['Content-Encoding' => ''] : [];
        if ($length !== null) {
            $expected['Content-Length'] = $length;
        }
        self::assertEquals($expected, $headers);
    }

    public function testHeadersAfterFramingFieldsAreStillSent(): void
    {
        $response = new Response(200, [
            'Content-Length' => '0',
            'Transfer-Encoding' => 'chunked',
            'X-Trace' => 'abc',
        ]);
        $outgoing = $this->outgoing();
        $outgoing->expects(self::once())->method('header')->with('X-Trace', ['abc']);
        (new SwooleEmitter())->emit($outgoing, $response);
    }

    public function testNumericHeaderNameIsSentAsString(): void
    {
        $response = (new Response())->withHeader('123', 'value');
        $outgoing = $this->outgoing();
        $outgoing->expects(self::once())->method('header')->with('123', ['value']);
        (new SwooleEmitter())->emit($outgoing, $response);
    }

    public static function compressionHeaders(): iterable
    {
        yield ['Content-Type', 'text/plain'];
        yield ['Content-Encoding', 'gzip'];
    }

    #[DataProvider('compressionHeaders')]
    public function testCompressionHeadersAreSentAsStrings(string $name, string $value): void
    {
        $outgoing = $this->outgoing();
        $outgoing->expects(self::once())->method('header')->with($name, $value);
        $response = new Response(200, [$name => $value]);
        (new SwooleEmitter())->emit($outgoing, $response);
    }

    public function testRejectedHeaderStopsEmission(): void
    {
        $outgoing = $this->createMock(SwooleResponse::class);
        $outgoing->method('status')->willReturn(true);
        $outgoing->method('header')->willReturn(false);
        $outgoing->expects(self::never())->method('end');
        $response = new Response(200, ['X-Test' => 'example']);
        self::assertFalse((new SwooleEmitter())->emit($outgoing, $response));
    }

    public static function framingHeaders(): iterable
    {
        yield ['Content-Encoding'];
        yield ['Content-Length'];
    }

    #[DataProvider('framingHeaders')]
    public function testRejectedFramingHeaderStopsEmission(string $rejected): void
    {
        $outgoing = $this->createMock(SwooleResponse::class);
        $outgoing->method('status')->willReturn(true);
        $outgoing->method('header')->willReturnCallback(static fn(string $name): bool => $name !== $rejected);
        $outgoing->expects(self::never())->method('end');
        self::assertFalse((new SwooleEmitter())->emit($outgoing, new Response(304)));
    }

    public function testRejectedStatusStopsEmission(): void
    {
        $outgoing = $this->createMock(SwooleResponse::class);
        $outgoing->method('status')->willReturn(false);
        $outgoing->expects(self::never())->method('header');
        $outgoing->expects(self::never())->method('end');
        self::assertFalse((new SwooleEmitter())->emit($outgoing, new Response(204)));
    }

    public function testUnreadableBodyFailsBeforeSendingHeaders(): void
    {
        $body = $this->createMock(StreamInterface::class);
        $body->method('isReadable')->willReturn(false);
        $body->expects(self::never())->method('read');
        $body->expects(self::never())->method('getContents');
        $outgoing = $this->createMock(SwooleResponse::class);
        $outgoing->expects(self::never())->method('header');
        $outgoing->expects(self::once())->method('status')->with(500);
        $outgoing->expects(self::once())->method('end')->with('Internal Server Error');
        $this->expectException(RuntimeException::class);
        (new SwooleEmitter())->emit($outgoing, new Response(200, ['X-Success' => 'yes'], $body));
    }

    public function testEmptyReadBeforeEofDoesNotCompleteResponse(): void
    {
        $body = $this->createStub(StreamInterface::class);
        $body->method('isReadable')->willReturn(true);
        $body->method('getSize')->willReturn(null);
        $body->method('eof')->willReturn(false);
        $body->method('read')->willReturn('');
        $outgoing = $this->createMock(SwooleResponse::class);
        $outgoing->expects(self::once())->method('status')->with(500);
        $outgoing->expects(self::once())->method('end')->with('Internal Server Error');
        $this->expectException(RuntimeException::class);
        (new SwooleEmitter())->emit($outgoing, new Response(200, [], $body));
    }

    public function testReadFailureAfterFirstChunkClosesConnection(): void
    {
        $body = $this->createStub(StreamInterface::class);
        $body->method('isReadable')->willReturn(true);
        $body->method('getSize')->willReturn(null);
        $body->method('read')
            ->willReturnOnConsecutiveCalls('first', self::throwException(new RuntimeException('Read failed')));
        $outgoing = $this->outgoing();
        $outgoing->expects(self::once())->method('write')->with('first')->willReturn(true);
        $outgoing->expects(self::once())->method('close');
        $outgoing->expects(self::never())->method('end');
        $this->expectExceptionMessage('Read failed');
        (new SwooleEmitter())->emit($outgoing, new Response(200, [], $body));
    }

    public function testSeekableBodyIsRewoundBeforeSending(): void
    {
        $body = (new StreamFactory())->createStream();
        $body->write('Hello');
        $outgoing = $this->outgoing();
        $outgoing->expects(self::once())->method('end')->with('Hello');
        (new SwooleEmitter())->emit($outgoing, new Response(200, [], $body));
    }

    public function testOneMegabyteIsSentInOneCall(): void
    {
        $content = str_repeat('a', 1_048_576);
        $body = (new StreamFactory())->createStream($content);
        $outgoing = $this->outgoing();
        $outgoing->expects(self::never())->method('write');
        $outgoing->expects(self::once())->method('end')->with($content);
        (new SwooleEmitter())->emit($outgoing, new Response(200, [], $body));
    }

    public function testSocketWithReportedSizeZeroIsStreamed(): void
    {
        [$reader, $writer] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        fwrite($writer, 'abcd');
        fclose($writer);
        $body = (new StreamFactory())->createStreamFromResource($reader);
        self::assertSame(0, $body->getSize());
        $outgoing = $this->outgoing();
        $chunks = [];
        $outgoing->method('write')->willReturnCallback(static function (string $chunk) use (&$chunks): bool {
            $chunks[] = $chunk;
            return true;
        });
        $outgoing->expects(self::once())->method('end')->with(null)->willReturn(true);
        self::assertTrue((new SwooleEmitter(2))->emit($outgoing, new Response(200, [], $body)));
        self::assertSame(['ab', 'cd'], $chunks);
    }

    public function testUnsizedStreamStopsReadingOnDisconnect(): void
    {
        $body = $this->createMock(StreamInterface::class);
        $body->method('isReadable')->willReturn(true);
        $body->method('getSize')->willReturn(null);
        $body->method('eof')->willReturn(false, false, true);
        $body->expects(self::never())->method('rewind');
        $body->expects(self::once())->method('read')->with(65_536)->willReturn('chunk');
        $outgoing = $this->outgoing();
        $outgoing->expects(self::never())->method('end');
        $outgoing->expects(self::once())->method('write')->with('chunk')->willReturn(false);
        (new SwooleEmitter())->emit($outgoing, new Response(200, [], $body));
    }

    public function testSingleByteChunks(): void
    {
        $body = $this->createMock(StreamInterface::class);
        $body->method('isReadable')->willReturn(true);
        $body->method('getSize')->willReturn(null);
        $body->method('eof')->willReturn(false, true);
        $body->expects(self::once())->method('read')->with(1)->willReturn('a');
        $outgoing = $this->outgoing();
        $outgoing->expects(self::once())->method('write')->with('a')->willReturn(true);
        (new SwooleEmitter(1))->emit($outgoing, new Response(200, [], $body));
    }

    public function testLargeBodyIsSentInChunks(): void
    {
        $content = str_repeat('a', 1_048_577);
        $body = (new StreamFactory())->createStream($content);
        $outgoing = $this->outgoing();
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

    private function outgoing(): SwooleResponse&MockObject
    {
        $outgoing = $this->createMock(SwooleResponse::class);
        $outgoing->method('status')->willReturn(true);
        $outgoing->method('header')->willReturn(true);
        return $outgoing;
    }
}
