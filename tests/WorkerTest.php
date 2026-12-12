<?php

declare(strict_types=1);

namespace Yiisoft\Yii\Runner\Swoole\Tests;

use HttpSoft\Message\Response;
use HttpSoft\Message\StreamFactory;
use HttpSoft\Message\UriFactory;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UriFactoryInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use stdClass;
use Swoole\Http\Request;
use Swoole\Http\Response as SwooleResponse;
use WeakReference;
use Yiisoft\Di\Container;
use Yiisoft\Di\StateResetter;
use Yiisoft\ErrorHandler\ErrorHandler;
use Yiisoft\ErrorHandler\Middleware\ErrorCatcher;
use Yiisoft\ErrorHandler\Renderer\PlainTextRenderer;
use Yiisoft\ErrorHandler\ThrowableResponseFactoryInterface;
use Yiisoft\Middleware\Dispatcher\MiddlewareDispatcher;
use Yiisoft\Middleware\Dispatcher\MiddlewareFactory;
use Yiisoft\Yii\Http\Application;
use Yiisoft\Yii\Http\Event\AfterEmit;
use Yiisoft\Yii\Http\Event\ApplicationShutdown;
use Yiisoft\Yii\Http\Event\ApplicationStartup;
use Yiisoft\Yii\Runner\Swoole\Internal\Worker;
use Yiisoft\Yii\Runner\Swoole\SwooleApplicationRunner;
use Yiisoft\Yii\Runner\Swoole\Tests\Support\RequestConverterFactory;

final class WorkerTest extends TestCase
{
    private MiddlewareInterface&MockObject $middleware;
    private ThrowableResponseFactoryInterface&MockObject $errors;
    private EventDispatcherInterface&MockObject $events;
    private SwooleResponse&MockObject $outgoing;
    private LoggerInterface&MockObject $logger;
    private int $resets = 0;

    protected function setUp(): void
    {
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->middleware = $this->createMock(MiddlewareInterface::class);
        $this->errors = $this->createMock(ThrowableResponseFactoryInterface::class);
        $this->events = $this->createMock(EventDispatcherInterface::class);
        $this->outgoing = $this->createMock(SwooleResponse::class);
        $this->outgoing->method('status')->willReturn(true);
        $this->outgoing->method('header')->willReturn(true);
    }

    public function testConcurrentRequestsAreRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new SwooleApplicationRunner(__DIR__, settings: ['enable_coroutine' => true]);
    }

    public function testWorkerLifecycle(): void
    {
        $events = [];
        $this->events->method('dispatch')->willReturnCallback(static function (object $event) use (&$events): object {
            $events[] = $event::class;
            return $event;
        });
        $worker = $this->worker();
        $worker->start();
        $worker->shutdown();
        self::assertSame([ApplicationStartup::class, ApplicationShutdown::class], $events);
    }

    public function testRequestsAreIndependent(): void
    {
        $requests = [];
        $this->middleware->method('process')->willReturnCallback(
            static function (ServerRequestInterface $request) use (&$requests): Response {
                $requests[] = $request;
                return new Response(201, ['Set-Cookie' => ['a=1', 'b=2']], (new StreamFactory())->createStream('OK'));
            },
        );
        $this->outgoing->expects(self::exactly(2))->method('status')->with(201);
        $this->outgoing->expects(self::exactly(2))->method('header')->with('Set-Cookie', ['a=1', 'b=2']);
        $this->outgoing->expects(self::exactly(2))->method('end')->with('OK');

        $worker = $this->worker();
        $request = Request::create(['parse_cookie' => true]);
        $request->parse("POST /orders?page=2 HTTP/1.1\r\nHost: localhost:9991\r\n"
            . "Cookie: id=1; token=a%3Bb\r\nContent-Length: 1\r\n\r\n0");
        $worker->handle($request, $this->outgoing);
        self::assertSame(1, $this->resets);
        $worker->handle($this->request(), $this->outgoing);

        self::assertSame(2, $this->resets);
        self::assertSame('http://localhost:9991/orders?page=2', (string) $requests[0]->getUri());
        self::assertSame('POST', $requests[0]->getMethod());
        self::assertSame('0', (string) $requests[0]->getBody());
        self::assertSame(['id' => '1', 'token' => 'a;b'], $requests[0]->getCookieParams());
        self::assertSame('id=1; token=a%3Bb', $requests[0]->getHeaderLine('Cookie'));
        self::assertSame(['page' => '2'], $requests[0]->getQueryParams());
        self::assertIsFloat($requests[0]->getAttribute('applicationStartTime'));
        self::assertSame([], $requests[1]->getCookieParams());
        self::assertFalse($requests[1]->hasHeader('Cookie'));
        self::assertSame([], $requests[1]->getQueryParams());
        self::assertSame('', (string) $requests[1]->getBody());
    }

    public function testOriginalCookieHeaderIsPreserved(): void
    {
        $request = Request::create(['parse_cookie' => false]);
        $request->parse("GET / HTTP/1.1\r\nHost: localhost\r\nCookie: token=a+b==\r\n\r\n");
        $header = null;
        $this->middleware->method('process')->willReturnCallback(
            static function (ServerRequestInterface $request) use (&$header): Response {
                $header = $request->getHeaderLine('Cookie');
                return new Response();
            },
        );
        $this->worker()->handle($request, $this->outgoing);
        self::assertSame('token=a+b==', $header);
    }

    public function testCustomReasonPhrase(): void
    {
        $this->middleware->method('process')->willReturn(new Response(422, reasonPhrase: 'Invalid order'));
        $this->outgoing->expects(self::once())->method('status')->with(422, 'Invalid order');
        $this->worker()->handle($this->request(), $this->outgoing);
    }

    public function testApplicationErrorUsesConvertedRequest(): void
    {
        $error = new RuntimeException();
        $this->middleware->method('process')->willThrowException($error);
        $this->errors->expects(self::once())->method('create')
            ->with(
                $error,
                self::callback(
                    static fn(ServerRequestInterface $request): bool => $request->getRequestTarget() === '/',
                ),
            )
            ->willReturn(new Response(503, [], (new StreamFactory())->createStream('Unavailable')));
        $this->outgoing->expects(self::once())->method('status')->with(503);
        $this->outgoing->expects(self::once())->method('end')->with('Unavailable');
        $this->worker()->handle($this->request(), $this->outgoing);
        self::assertSame(1, $this->resets);
    }

    public function testConversionErrorReturnsGenericResponse(): void
    {
        $factory = $this->createStub(UriFactoryInterface::class);
        $factory->method('createUri')->willThrowException(new RuntimeException('Private details'));
        $this->logger->expects(self::once())->method('error')->with('Private details');
        $this->middleware->expects(self::never())->method('process');
        $this->outgoing->expects(self::once())->method('status')->with(500);
        $this->outgoing->expects(self::once())->method('end')->with('Internal Server Error');
        $this->worker($factory)->handle($this->request(), $this->outgoing);
        self::assertSame(1, $this->resets);
    }

    public function testHeadConversionFailureOmitsErrorBody(): void
    {
        $factory = $this->createStub(UriFactoryInterface::class);
        $factory->method('createUri')->willThrowException(new RuntimeException());
        $this->outgoing->expects(self::once())->method('status')->with(500);
        $this->outgoing->expects(self::once())->method('end')->with('');
        $this->worker($factory)->handle($this->request('HEAD'), $this->outgoing);
    }

    public function testHeadOmitsBody(): void
    {
        $body = (new StreamFactory())->createStream('Content');
        $this->middleware->method('process')->willReturn(new Response(200, [], $body));
        $this->outgoing->expects(self::once())->method('end')->with(null);
        $this->worker()->handle($this->request('HEAD'), $this->outgoing);
    }

    public function testErrorRenderingFailureStillResetsState(): void
    {
        $this->middleware->method('process')->willThrowException(new RuntimeException());
        $this->errors->method('create')->willThrowException(new RuntimeException());
        $this->outgoing->expects(self::once())->method('status')->with(500);
        $this->outgoing->expects(self::once())->method('end')->with('Internal Server Error');
        $this->worker()->handle($this->request(), $this->outgoing);
        self::assertSame(1, $this->resets);
    }

    public static function emissionOutcomes(): iterable
    {
        yield 'buffered success' => [200, 'ok', true, true];
        yield 'bodyless success' => [204, '', true, true];
        yield 'stream success' => [200, null, true, true];
        yield 'buffered end failed' => [200, 'ok', true, false];
        yield 'bodyless end failed' => [204, '', true, false];
        yield 'stream write failed' => [200, null, false, false];
        yield 'stream end failed' => [200, null, true, false];
    }

    #[DataProvider('emissionOutcomes')]
    public function testAfterEmitReceivesOnlyCompletedResponses(
        int $status,
        ?string $content,
        bool $write,
        bool $end,
    ): void {
        $body = (new StreamFactory())->createStream($content ?? str_repeat('x', 1_048_577));
        $response = new Response($status, [], $body);
        $this->middleware->method('process')->willReturn($response);
        $this->outgoing->method('write')->willReturn($write);
        $this->outgoing->expects($write ? self::once() : self::never())->method('end')->willReturn($end);
        $this->outgoing->expects($end ? self::never() : self::once())->method('close');
        $this->assertAfterEmit($end ? $response : null);
    }

    public function testFailedBodyDoesNotReportSuccessToAfterEmit(): void
    {
        $body = (new StreamFactory())->createStreamFromFile('/dev/null', 'w');
        $this->middleware->method('process')->willReturn(new Response(200, [], $body));
        $this->outgoing->expects(self::once())->method('status')->with(500);
        $this->outgoing->expects(self::once())->method('end')->with('Internal Server Error');
        $this->assertAfterEmit(null);
    }

    public function testFailedEmissionIsNotRetried(): void
    {
        $this->middleware->method('process')->willReturn(new Response());
        $this->outgoing->expects(self::once())->method('end')->willThrowException(new RuntimeException());
        $this->worker()->handle($this->request(), $this->outgoing);
        self::assertSame(1, $this->resets);
    }

    public function testAfterEmitFailureStillResetsState(): void
    {
        $this->middleware->method('process')->willReturn(new Response());
        $this->events->method('dispatch')->willReturnCallback(static function (object $event): object {
            if ($event instanceof AfterEmit) {
                throw new RuntimeException('Listener failed.');
            }
            return $event;
        });
        $this->expectExceptionMessage('Listener failed.');
        try {
            $this->worker()->handle($this->request(), $this->outgoing);
        } finally {
            self::assertSame(1, $this->resets);
        }
    }

    public function testFailedFallbackResponseStillResetsState(): void
    {
        $this->middleware->method('process')->willThrowException(new RuntimeException());
        $this->errors->method('create')->willThrowException(new RuntimeException());
        $this->outgoing->method('end')->willThrowException(new RuntimeException('Client disconnected.'));
        $this->expectExceptionMessage('Client disconnected.');
        try {
            $this->worker()->handle($this->request(), $this->outgoing);
        } finally {
            self::assertSame(1, $this->resets);
        }
    }

    public function testRequestCyclesAreCollected(): void
    {
        $reference = null;
        $this->middleware->method('process')->willReturnCallback(static function () use (&$reference): Response {
            $object = new stdClass();
            $object->cycle = $object;
            $reference = WeakReference::create($object);
            return new Response();
        });

        $this->worker()->handle($this->request(), $this->outgoing);
        self::assertNull($reference->get());
    }

    private function assertAfterEmit(?Response $expected): void
    {
        $afterEmit = null;
        $this->events->method('dispatch')->willReturnCallback(
            static function (object $event) use (&$afterEmit): object {
                if ($event instanceof AfterEmit) {
                    $afterEmit = $event;
                }
                return $event;
            },
        );
        $this->worker()->handle($this->request(), $this->outgoing);
        self::assertInstanceOf(AfterEmit::class, $afterEmit);
        self::assertSame($expected, $afterEmit->response);
        self::assertSame(1, $this->resets);
    }

    private function request(string $method = 'GET'): Request
    {
        $request = Request::create();
        $request->parse("$method / HTTP/1.1\r\nHost: localhost\r\n\r\n");
        return $request;
    }

    private function worker(UriFactoryInterface $uriFactory = new UriFactory()): Worker
    {
        $container = new Container();
        return new Worker(
            new Application(
                (new MiddlewareDispatcher(new MiddlewareFactory($container)))
                    ->withMiddlewares([fn() => $this->middleware]),
                $this->events,
            ),
            new ErrorCatcher($this->errors),
            new ErrorHandler($this->logger, new PlainTextRenderer()),
            new StateResetter($container, [function (): void {
                $this->resets++;
            }]),
            RequestConverterFactory::create($uriFactory),
        );
    }
}
