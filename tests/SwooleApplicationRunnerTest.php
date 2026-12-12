<?php

declare(strict_types=1);

namespace Yiisoft\Yii\Runner\Swoole\Tests;

use HttpSoft\Message\Response;
use HttpSoft\Message\ServerRequestFactory;
use HttpSoft\Message\StreamFactory;
use HttpSoft\Message\UploadedFileFactory;
use HttpSoft\Message\UriFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\ServerRequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\UploadedFileFactoryInterface;
use Psr\Http\Message\UriFactoryInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Log\NullLogger;
use RuntimeException;
use Swoole\Http\Request;
use Swoole\Http\Response as SwooleResponse;
use Swoole\Http\Server;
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

use function ini_get;

use const E_USER_WARNING;
use const E_ALL;

final class SwooleApplicationRunnerTest extends TestCase
{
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

    public static function workerModes(): iterable
    {
        yield 'default' => [false];
        yield 'debug with event checks' => [true];
    }

    #[DataProvider('workerModes')]
    public function testWorkerLifecycle(bool $debug): void
    {
        $events = [];
        $dispatcher = $this->createStub(EventDispatcherInterface::class);
        $dispatcher->method('dispatch')->willReturnCallback(static function (object $event) use (&$events): object {
            $events[] = $event::class;
            return $event;
        });
        $middleware = $this->createStub(MiddlewareInterface::class);
        $middleware->method('process')->willReturn(new Response(201));
        $middlewares = new MiddlewareDispatcher(new MiddlewareFactory(new Container()));
        $application = new Application(
            $middlewares->withMiddlewares([static fn() => $middleware]),
            $dispatcher,
        );
        $temporary = new ErrorHandler(new NullLogger(), new PlainTextRenderer());
        $errorHandler = new ErrorHandler(new NullLogger(), new PlainTextRenderer());
        $container = new Container(ContainerConfig::create()->withDefinitions([
            Application::class => $application,
            ErrorHandler::class => static function () use ($errorHandler): ErrorHandler {
                self::assertErrorHandlerIsRegistered();
                return $errorHandler;
            },
            ThrowableResponseFactoryInterface::class => $this->createStub(ThrowableResponseFactoryInterface::class),
            ServerRequestFactoryInterface::class => new ServerRequestFactory(),
            UriFactoryInterface::class => new UriFactory(),
            UploadedFileFactoryInterface::class => new UploadedFileFactory(),
            StreamFactoryInterface::class => new StreamFactory(),
        ]));
        $config = $this->createMock(ConfigInterface::class);
        $groups = [];
        $config->method('has')->willReturnCallback(static function (string $group) use (&$groups): bool {
            $groups[] = $group;
            return $group === 'bootstrap-web';
        });
        $config->method('get')->willReturn([static function () use (&$events): void {
            $events[] = 'bootstrap';
        }]);

        $server = $this->createMock(Server::class);
        $server->expects(self::once())->method('set')->with(['enable_coroutine' => false, 'worker_num' => 2]);
        $callbacks = [];
        $server->method('on')->willReturnCallback(
            static function (string $event, callable $callback) use (&$callbacks): bool {
                $callbacks[$event] = $callback;
                return true;
            },
        );
        $server->expects(self::once())->method('start')->willReturnCallback(static function () use (&$events): bool {
            $events[] = 'server';
            return true;
        });
        $options = $debug ? ['debug' => true, 'checkEvents' => true, 'temporaryErrorHandler' => $temporary] : [];
        $runner = new SwooleApplicationRunner(
            __DIR__,
            ...$options,
            settings: ['worker_num' => 2],
            serverFactory: static function (string $host, int $port) use ($server): Server {
                self::assertSame('127.0.0.1', $host);
                self::assertSame(9501, $port);
                return $server;
            },
        );
        $runner->withConfig($config)->withContainer($container)->run();

        $request = Request::create();
        $request->parse("GET / HTTP/1.1\r\nHost: localhost\r\n\r\n");
        $response = $this->createMock(SwooleResponse::class);
        $response->expects(self::once())->method('status')->with(201);
        $displayErrors = ini_get('display_errors');
        $reporting = error_reporting(E_ALL);
        try {
            $callbacks['WorkerStart']();
            self::assertSame($debug ? ['bootstrap-web', 'events-web'] : ['bootstrap-web'], $groups);
            self::assertErrorHandlerIsRegistered();
            $callbacks['Request']($request, $response);
            $callbacks['WorkerStop']();
            $error = new RuntimeException('secret');
            self::assertSame($debug, str_contains((string) $errorHandler->handle($error), 'secret'));
            self::assertSame($debug, str_contains((string) $temporary->handle($error), 'secret'));
        } finally {
            $errorHandler->unregister();
            restore_error_handler();
            restore_exception_handler();
            $temporaryHandler = set_error_handler(static fn(): bool => false);
            restore_error_handler();
            restore_error_handler();
            restore_exception_handler();
            ini_set('display_errors', $displayErrors);
            error_reporting($reporting);
        }

        self::assertFalse($temporaryHandler(E_USER_WARNING, 'After shutdown', __FILE__, __LINE__));
        self::assertSame([
            'server',
            'bootstrap',
            ApplicationStartup::class,
            BeforeRequest::class,
            AfterRequest::class,
            AfterEmit::class,
            ApplicationShutdown::class,
        ], $events);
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
