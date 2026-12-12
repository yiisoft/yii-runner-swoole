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
use Yiisoft\Yii\Runner\Swoole\Internal\ServerFactory;
use Yiisoft\Yii\Runner\Swoole\Internal\Worker;

use function phpversion;

/**
 * Runs a Yii HTTP application in each Swoole worker process.
 */
final class SwooleApplicationRunner extends ApplicationRunner
{
    private ?Worker $worker = null;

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
        $server = (new ServerFactory(phpversion('swoole')))->create(
            $this->host,
            $this->port,
            $this->settings,
            $this->serverFactory,
        );
        $server->on('WorkerStart', function (Server $server): void {
            // Build services after the fork so workers do not share database connections.
            $this->worker = $this->createWorker($server);
            $this->worker->start();
        });
        $server->on('Request', function (Request $request, Response $response): void {
            if ($this->worker === null) {
                throw new RuntimeException('Cannot handle a request outside the worker lifecycle.');
            }
            $this->worker->handle($request, $response);
        });
        $server->on('WorkerStop', function (): void {
            $this->worker?->shutdown();
            $this->worker = null;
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

        /** @var Application $application */
        $application = $container->get(Application::class);
        /** @var ErrorCatcher $errorCatcher */
        $errorCatcher = $container->get(ErrorCatcher::class);
        /** @var StateResetter $stateResetter */
        $stateResetter = $container->get(StateResetter::class);
        /** @var ServerRequestFactoryInterface $requestFactory */
        $requestFactory = $container->get(ServerRequestFactoryInterface::class);
        /** @var UriFactoryInterface $uriFactory */
        $uriFactory = $container->get(UriFactoryInterface::class);
        /** @var UploadedFileFactoryInterface $uploadedFileFactory */
        $uploadedFileFactory = $container->get(UploadedFileFactoryInterface::class);
        /** @var StreamFactoryInterface $streamFactory */
        $streamFactory = $container->get(StreamFactoryInterface::class);

        return new Worker(
            $application,
            $errorCatcher,
            $errorHandler,
            $stateResetter,
            new RequestConverter(
                $requestFactory,
                $uriFactory,
                $uploadedFileFactory,
                $streamFactory,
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
