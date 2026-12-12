<?php

declare(strict_types=1);

namespace Yiisoft\Yii\Runner\Swoole\Tests;

use HttpSoft\Message\Response;
use HttpSoft\Message\ServerRequestFactory;
use HttpSoft\Message\StreamFactory;
use HttpSoft\Message\UploadedFileFactory;
use HttpSoft\Message\UriFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\ServerRequestFactoryInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\UploadedFileFactoryInterface;
use Psr\Http\Message\UriFactoryInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Log\NullLogger;
use RuntimeException;
use Swoole\Exception as SwooleException;
use Swoole\Http\Request;
use Swoole\Http\Response as SwooleResponse;
use Swoole\Http\Server;
use Swoole\Server\Port;
use Yiisoft\Config\ConfigInterface;
use Yiisoft\Di\Container;
use Yiisoft\Di\ContainerConfig;
use Yiisoft\ErrorHandler\ErrorHandler;
use Yiisoft\ErrorHandler\Exception\ErrorException;
use Yiisoft\ErrorHandler\Renderer\PlainTextRenderer;
use Yiisoft\ErrorHandler\ThrowableResponseFactoryInterface;
use Yiisoft\Middleware\Dispatcher\MiddlewareDispatcher;
use Yiisoft\Middleware\Dispatcher\MiddlewareFactory;
use Yiisoft\Yii\Http\Application;
use Yiisoft\Yii\Http\Event\AfterEmit;
use Yiisoft\Yii\Http\Event\AfterRequest;
use Yiisoft\Yii\Http\Event\ApplicationShutdown;
use Yiisoft\Yii\Http\Event\ApplicationStartup;
use Yiisoft\Yii\Http\Event\BeforeRequest;
use Yiisoft\Yii\Runner\Swoole\SwooleApplicationRunner;

use const E_ALL;
use const E_USER_WARNING;
use const UPLOAD_ERR_NO_FILE;

final class SwooleApplicationRunnerTest extends TestCase
{
    private array $events = [];
    private array $groups = [];
    private ServerRequestInterface $received;
    private mixed $bootstrapHandler;

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testDefaultServerReportsOccupiedPort(): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $address = stream_socket_get_name($socket, false);
        [, $port] = explode(':', $address);

        try {
            $this->expectException(SwooleException::class);
            $this->expectExceptionMessage($address);
            (new SwooleApplicationRunner(__DIR__, port: (int) $port))->run();
        } finally {
            fclose($socket);
        }
    }

    public function testCommonParametersMergeRecursively(): void
    {
        $runner = new SwooleApplicationRunner(__DIR__ . '/Support', configMergePlanFile: 'plan.php');
        self::assertSame(['items' => ['first', 'second']], $runner->getConfig()->get('params'));
    }

    public function testCommonEventsMergeInReverseOrder(): void
    {
        $runner = new SwooleApplicationRunner(__DIR__ . '/Support', configMergePlanFile: 'plan.php');
        self::assertSame(['items' => ['second', 'first']], $runner->getConfig()->get('events'));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testRepeatedWorkerStopShutsDownOnlyOnce(): void
    {
        $callbacks = $this->runServer();
        $callbacks['WorkerStop']();
        $callbacks['WorkerStop']();
        self::assertSame(1, array_count_values($this->events)[ApplicationShutdown::class]);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testStoppedWorkerCannotHandleRequests(): void
    {
        $callbacks = $this->runServer();
        $callbacks['WorkerStop']();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Cannot handle a request outside the worker lifecycle.');
        $callbacks['Request'](Request::create(), $this->createStub(SwooleResponse::class));
    }

    public static function workerModes(): iterable
    {
        yield 'default' => [false];
        yield 'enabled' => [true];
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testWorkerLifecycle(): void
    {
        $callbacks = $this->runServer();
        $request = Request::create();
        $request->parse("GET / HTTP/1.1\r\nHost: localhost\r\n\r\n");
        $response = $this->createMock(SwooleResponse::class);
        $response->expects(self::once())->method('status')->with(201);
        $callbacks['Request']($request, $response);
        $callbacks['WorkerStop']();

        self::assertSame([
            'server',
            'bootstrap',
            ApplicationStartup::class,
            BeforeRequest::class,
            AfterRequest::class,
            AfterEmit::class,
            ApplicationShutdown::class,
        ], $this->events);
    }

    #[DataProvider('workerModes')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testEventChecks(bool $debug): void
    {
        $this->runServer($debug);
        self::assertSame($debug ? ['bootstrap-web', 'events-web'] : ['bootstrap-web'], $this->groups);
    }

    #[DataProvider('workerModes')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testWorkerErrorHandlers(bool $debug): void
    {
        error_reporting(E_ALL);
        $temporary = new ErrorHandler(new NullLogger(), new PlainTextRenderer());
        $handler = new ErrorHandler(new NullLogger(), new PlainTextRenderer());
        $this->runServer($debug, $temporary, $handler);
        self::assertErrorHandlerIsRegistered();
        self::assertFalse(($this->bootstrapHandler)(E_USER_WARNING, 'After bootstrap', __FILE__, __LINE__));
        $error = new RuntimeException('secret');
        self::assertSame($debug, str_contains((string) $handler->handle($error), 'secret'));
        self::assertSame($debug, str_contains((string) $temporary->handle($error), 'secret'));
    }

    #[DataProvider('workerModes')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testUploadSettings(bool $enabled): void
    {
        $callbacks = $this->runServer(settings: $enabled ? ['http_parse_files' => true] : []);
        $request = Request::create();
        $request->parse("POST / HTTP/1.1\r\nHost: localhost\r\n\r\n");
        $file = ['tmp_name' => '', 'error' => UPLOAD_ERR_NO_FILE, 'size' => 0, 'name' => '', 'type' => ''];
        $request->files = [
            'docs' => $enabled
                ? array_map(static fn(mixed $value): array => ['error' => $value], $file)
                : ['error' => $file],
        ];
        $callbacks['Request']($request, $this->createStub(SwooleResponse::class));

        self::assertSame(UPLOAD_ERR_NO_FILE, $this->received->getUploadedFiles()['docs']['error']->getError());
    }

    public static function listeners(): iterable
    {
        yield 'plain' => ['Request', 'http://127.0.0.2:9501/', null];
        yield 'secure' => ['SecureRequest', 'https://127.0.0.1:9501/', 'on'];
        yield 'IPv6 wildcard' => ['Ipv6Request', 'http://[::1]:9501/', null];
        yield 'wildcard' => ['WildcardRequest', 'http://127.0.0.1:9501/', null];
    }

    #[DataProvider('listeners')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testListenerDeterminesRequestUri(string $callback, string $uri, ?string $https): void
    {
        $callbacks = $this->runServer();
        $request = Request::create();
        $request->parse("GET / HTTP/1.0\r\n\r\n");
        $request->server['server_port'] = 9501;
        $request->server['server_addr'] = $callback === 'Ipv6Request' ? '::1' : '127.0.0.1';
        $callbacks[$callback]($request, $this->createStub(SwooleResponse::class));

        self::assertSame($uri, (string) $this->received->getUri());
        self::assertSame($https, $this->received->getServerParams()['HTTPS'] ?? null);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testSecondaryListenerKeepsItsOwnRequestHandler(): void
    {
        $listener = $this->createMock(Port::class);
        $listener->method('getCallback')->with('Request')->willReturn(static function (): void {});
        $listener->expects(self::never())->method('on');

        $this->runServer(customListener: $listener);
    }

    private function runServer(
        bool $debug = false,
        ?ErrorHandler $temporary = null,
        ?ErrorHandler $errorHandler = null,
        array $settings = [],
        ?Port $customListener = null,
    ): array {
        $dispatcher = $this->createStub(EventDispatcherInterface::class);
        $dispatcher->method('dispatch')->willReturnCallback(function (object $event): object {
            $this->events[] = $event::class;
            return $event;
        });
        $middleware = $this->createStub(MiddlewareInterface::class);
        $middleware->method('process')->willReturnCallback(function (ServerRequestInterface $request): Response {
            $this->received = $request;
            return new Response(201);
        });
        $middlewares = new MiddlewareDispatcher(new MiddlewareFactory(new Container()));
        $application = new Application(
            $middlewares->withMiddlewares([static fn() => $middleware]),
            $dispatcher,
        );
        $container = new Container(ContainerConfig::create()->withDefinitions([
            Application::class => $application,
            ErrorHandler::class => function () use ($errorHandler): ErrorHandler {
                if ($errorHandler !== null) {
                    self::assertErrorHandlerIsRegistered();
                    $this->bootstrapHandler = set_error_handler(static fn(): bool => false);
                    restore_error_handler();
                }
                return $errorHandler ?? new ErrorHandler(new NullLogger(), new PlainTextRenderer());
            },
            ThrowableResponseFactoryInterface::class => $this->createStub(ThrowableResponseFactoryInterface::class),
            ServerRequestFactoryInterface::class => new ServerRequestFactory(),
            UriFactoryInterface::class => new UriFactory(),
            UploadedFileFactoryInterface::class => new UploadedFileFactory(),
            StreamFactoryInterface::class => new StreamFactory(),
        ]));
        $config = $this->createMock(ConfigInterface::class);
        $config->method('has')->willReturnCallback(function (string $group): bool {
            $this->groups[] = $group;
            return $group === 'bootstrap-web';
        });
        $config->method('get')->willReturn([function (): void {
            $this->events[] = 'bootstrap';
        }]);

        $server = $this->createMock(Server::class);
        $server->setting = $settings;
        $server->expects(self::once())->method('set')->with(['enable_coroutine' => false, 'worker_num' => 2]);
        $callbacks = [];
        $listeners = [];
        $hosts = [
            'Request' => '127.0.0.2',
            'SecureRequest' => '127.0.0.1',
            'WildcardRequest' => '0.0.0.0',
            'Ipv6Request' => '::',
        ];
        foreach ($hosts as $name => $host) {
            $listener = $this->createMock(Port::class);
            $listener->port = 9501;
            $listener->host = $host;
            $listener->ssl = $name === 'SecureRequest';
            $listeners[] = $listener;
            $listener->method('getCallback')->willReturn($name === 'Request' ? static function (): void {} : null);
            $listener->expects(self::once())->method('on')->with('Request')->willReturnCallback(
                static function (string $event, callable $callback) use (&$callbacks, $name): bool {
                    $callbacks[$name] = $callback;
                    return true;
                },
            );
        }
        if ($customListener !== null) {
            $listeners[] = $customListener;
        }
        $server->ports = $listeners;
        $server->method('on')->willReturnCallback(
            static function (string $event, callable $callback) use (&$callbacks): bool {
                $callbacks[$event] = $callback;
                return true;
            },
        );
        $server->expects(self::once())->method('start')->willReturnCallback(function (): bool {
            $this->events[] = 'server';
            return true;
        });
        $options = $debug ? ['debug' => true, 'checkEvents' => true] : [];
        $runner = new SwooleApplicationRunner(
            __DIR__,
            ...$options,
            temporaryErrorHandler: $temporary,
            settings: ['worker_num' => 2],
            serverFactory: static function (string $host, int $port) use ($server): Server {
                self::assertSame('127.0.0.1', $host);
                self::assertSame(9501, $port);
                return $server;
            },
        );
        $runner->withConfig($config)->withContainer($container)->run();

        $callbacks['WorkerStart']($server);
        return $callbacks;
    }

    private static function assertErrorHandlerIsRegistered(): void
    {
        try {
            trigger_error('Worker warning.', E_USER_WARNING);
            self::fail('Expected Yii to convert the warning to an exception.');
        } catch (ErrorException $exception) {
            self::assertSame('Worker warning.', $exception->getMessage());
        }
    }
}
