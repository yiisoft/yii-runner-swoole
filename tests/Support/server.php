<?php

declare(strict_types=1);

use HttpSoft\Message\Response;
use HttpSoft\Message\ServerRequestFactory;
use HttpSoft\Message\StreamFactory;
use HttpSoft\Message\UploadedFileFactory;
use HttpSoft\Message\UriFactory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestFactoryInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\UploadedFileFactoryInterface;
use Psr\Http\Message\UriFactoryInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\NullLogger;
use Swoole\Http\Server;
use Yiisoft\Di\Container;
use Yiisoft\Di\ContainerConfig;
use Yiisoft\ErrorHandler\ErrorHandler;
use Yiisoft\ErrorHandler\Renderer\PlainTextRenderer;
use Yiisoft\ErrorHandler\ThrowableResponseFactoryInterface;
use Yiisoft\Middleware\Dispatcher\MiddlewareDispatcher;
use Yiisoft\Middleware\Dispatcher\MiddlewareFactory;
use Yiisoft\Yii\Http\Application;
use Yiisoft\Yii\Runner\Swoole\SwooleApplicationRunner;

require \dirname(__DIR__, 2) . '/vendor/autoload.php';

$middleware = new class implements MiddlewareInterface {
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $streams = new StreamFactory();
        return match ($request->getUri()->getPath()) {
            '/empty' => new Response(204),
            '/cached' => new Response(304),
            '/cached-known' => new Response(304, ['Content-Length' => '5']),
            '/encoded' => new Response(200, ['Content-Encoding' => 'gzip', 'Content-Length' => '123']),
            '/known' => new Response(200, ['Content-Length' => '5'], $streams->createStream('Hello')),
            '/compress' => new Response(
                200,
                ['Content-Type' => 'text/plain', 'Set-Cookie' => ['a=1', 'b=2']],
                $streams->createStream(str_repeat('example', 1024)),
            ),
            '/framing' => new Response(200, ['Transfer-Encoding' => 'chunked'], $streams->createStream('Hello')),
            '/large' => new Response(
                200,
                ['Content-Length' => '1048577'],
                $streams->createStream(str_repeat('x', 1_048_577)),
            ),
            '/broken' => new Response(200, ['X-Success' => 'yes'], $streams->createStreamFromFile('/dev/null', 'w')),
            '/upload' => new Response(200, [], $request->getUploadedFiles()['docs']['page'][0]->getStream()),
            default => new Response(200, [], $streams->createStream((string) $request->getUri())),
        };
    }
};
$dispatcher = new MiddlewareDispatcher(new MiddlewareFactory(new Container()));
$container = new Container(ContainerConfig::create()->withDefinitions([
    Application::class => new Application($dispatcher->withMiddlewares([static fn() => $middleware])),
    ErrorHandler::class => new ErrorHandler(new NullLogger(), new PlainTextRenderer()),
    ThrowableResponseFactoryInterface::class => new class implements ThrowableResponseFactoryInterface {
        public function create(Throwable $throwable, ServerRequestInterface $request): ResponseInterface
        {
            return new Response(500);
        }
    },
    ServerRequestFactoryInterface::class => new ServerRequestFactory(),
    UriFactoryInterface::class => new UriFactory(),
    UploadedFileFactoryInterface::class => new UploadedFileFactory(),
    StreamFactoryInterface::class => new StreamFactory(),
]));

$runner = new SwooleApplicationRunner(
    rootPath: __DIR__,
    configMergePlanFile: 'plan.php',
    port: 0,
    settings: [
        'worker_num' => 1,
        'open_http2_protocol' => version_compare(SWOOLE_VERSION, '6.3.0', '>='),
        'http_parse_files' => true,
        'http_compression_types' => ['text/plain'],
        'ssl_cert_file' => $argv[1],
        'ssl_key_file' => $argv[2],
        'max_wait_time' => 1,
    ],
    serverFactory: static function (string $host, int $port): Server {
        $server = new Server($host, $port, SWOOLE_PROCESS, SWOOLE_SOCK_TCP | SWOOLE_SSL);
        $server->on('Start', static function (Server $server): void {
            echo $server->port . "\n";
        });
        return $server;
    },
);
$runner->withContainer($container)->run();
