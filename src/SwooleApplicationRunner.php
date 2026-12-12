<?php

declare(strict_types=1);

namespace Yiisoft\Yii\Runner\Swoole;

use Closure;
use InvalidArgumentException;
use Psr\Http\Message\ServerRequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\UploadedFileFactoryInterface;
use Psr\Http\Message\UriFactoryInterface;
use Psr\Log\NullLogger;
use RuntimeException;
use Swoole\Http\Request;
use Swoole\Http\Response;
use Swoole\Http\Server;
use Yiisoft\Di\StateResetter;
use Yiisoft\ErrorHandler\ErrorHandler;
use Yiisoft\ErrorHandler\Middleware\ErrorCatcher;
use Yiisoft\ErrorHandler\Renderer\PlainTextRenderer;
use Yiisoft\Yii\Http\Application;
use Yiisoft\Yii\Runner\ApplicationRunner;
use Yiisoft\Yii\Runner\Swoole\Internal\RequestConverter;
use Yiisoft\Yii\Runner\Swoole\Internal\Worker;

use function extension_loaded;
use function version_compare;

use const SWOOLE_PROCESS;
use const SWOOLE_VERSION;

/**
 * Runs a Yii HTTP application in each Swoole worker process.
 */
final class SwooleApplicationRunner extends ApplicationRunner
{
    /** @psalm-suppress PropertyNotSetInConstructor Initialized after Swoole forks the worker. */
    private Worker $worker;

    /**
     * @param string $rootPath Absolute path to the project root.
     * @param list<string> $nestedParamsGroups Groups to merge recursively into the web parameters.
     * @param list<string> $nestedEventsGroups Groups to merge recursively in reverse order into the web events.
     * @param list<object> $configModifiers Additional configuration modifiers.
     * @param ErrorHandler|null $temporaryErrorHandler Handles errors while the worker builds its container.
     * @param (Closure(string, int): Server)|null $serverFactory Creates a server for the given host and port.
     * @param array<string, mixed> $settings Options for {@see Server::set()}. Workers handle requests sequentially.
     */
    public function __construct(
        string $rootPath,
        bool $debug = false,
        bool $checkEvents = false,
        ?string $environment = null,
        string $bootstrapGroup = 'bootstrap-web',
        string $eventsGroup = 'events-web',
        string $diGroup = 'di-web',
        string $diProvidersGroup = 'di-providers-web',
        string $diDelegatesGroup = 'di-delegates-web',
        string $diTagsGroup = 'di-tags-web',
        string $paramsGroup = 'params-web',
        array $nestedParamsGroups = ['params'],
        array $nestedEventsGroups = ['events'],
        array $configModifiers = [],
        string $configDirectory = 'config',
        string $vendorDirectory = 'vendor',
        string $configMergePlanFile = '.merge-plan.php',
        private readonly ?ErrorHandler $temporaryErrorHandler = null,
        private readonly string $host = '127.0.0.1',
        private readonly int $port = 9501,
        private readonly array $settings = [],
        private readonly SwooleEmitter $emitter = new SwooleEmitter(),
        private readonly ?Closure $serverFactory = null,
    ) {
        if (!empty($settings['enable_coroutine'])) {
            throw new InvalidArgumentException('Concurrent requests cannot share a Yii worker container.');
        }

        parent::__construct(
            $rootPath,
            $debug,
            $checkEvents,
            $environment,
            $bootstrapGroup,
            $eventsGroup,
            $diGroup,
            $diProvidersGroup,
            $diDelegatesGroup,
            $diTagsGroup,
            $paramsGroup,
            $nestedParamsGroups,
            $nestedEventsGroups,
            $configModifiers,
            $configDirectory,
            $vendorDirectory,
            $configMergePlanFile,
        );
    }

    public function run(): void
    {
        if (!extension_loaded('swoole')) {
            throw new RuntimeException('The Swoole extension is required.');
        }

        $server = $this->serverFactory === null
            ? new Server($this->host, $this->port, SWOOLE_PROCESS)
            : ($this->serverFactory)($this->host, $this->port);
        $server->set(['enable_coroutine' => false] + $this->settings);
        // Older HTTP/2 implementations replace HEAD and 304 lengths with the empty body size.
        foreach ($server->ports ?? [] as $listener) {
            if (!empty($listener->setting['open_http2_protocol']) && version_compare(SWOOLE_VERSION, '6.3.0', '<')) {
                throw new RuntimeException('HTTP/2 requires Swoole 6.3 or later.');
            }
        }
        $server->on('WorkerStart', function (Server $server): void {
            // Build services after the fork so workers do not share database connections.
            $this->worker = $this->createWorker($server);
            $this->worker->start();
        });
        $server->on('Request', function (Request $request, Response $response): void {
            $this->worker->handle($request, $response);
        });
        $server->on('WorkerStop', function (): void {
            if (isset($this->worker)) {
                $this->worker->shutdown();
            }
        });
        $server->start();
    }

    private function createWorker(Server $server): Worker
    {
        $temporary = $this->temporaryErrorHandler ?? new ErrorHandler(new NullLogger(), new PlainTextRenderer());
        $this->registerErrorHandler($temporary);
        $container = $this->getContainer();
        /** @var ErrorHandler $errorHandler */
        $errorHandler = $container->get(ErrorHandler::class);
        $temporary->unregister();
        $this->registerErrorHandler($errorHandler);
        $this->runBootstrap();
        $this->checkEvents();

        $securePorts = [];
        foreach ($server->ports ?? [] as $listener) {
            if ($listener->ssl) {
                $securePorts[] = $listener->port;
            }
        }

        return new Worker(
            $container->get(Application::class),
            $container->get(ErrorCatcher::class),
            $errorHandler,
            $container->get(StateResetter::class),
            new RequestConverter(
                $container->get(ServerRequestFactoryInterface::class),
                $container->get(UriFactoryInterface::class),
                $container->get(UploadedFileFactoryInterface::class),
                $container->get(StreamFactoryInterface::class),
                $securePorts,
                (bool) ($server->setting['http_parse_files'] ?? false),
            ),
            $this->emitter,
        );
    }

    private function registerErrorHandler(ErrorHandler $handler): void
    {
        if ($this->debug) {
            $handler->debug();
        }
        $handler->register();
    }
}
