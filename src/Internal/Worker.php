<?php

declare(strict_types=1);

namespace Yiisoft\Yii\Runner\Swoole\Internal;

use Ilex\SwoolePsr7\SwooleServerRequestConverter;
use Swoole\Http\Request;
use Swoole\Http\Response;
use Throwable;
use Yiisoft\Di\StateResetter;
use Yiisoft\ErrorHandler\ErrorHandler;
use Yiisoft\ErrorHandler\Middleware\ErrorCatcher;
use Yiisoft\Yii\Http\Application;
use Yiisoft\Yii\Http\Handler\ThrowableHandler;
use Yiisoft\Yii\Runner\Swoole\SwooleEmitter;

use function gc_collect_cycles;
use function http_build_query;
use function microtime;

use const PHP_QUERY_RFC3986;

/**
 * @internal
 */
final readonly class Worker
{
    public function __construct(
        private Application $application,
        private ErrorCatcher $errorCatcher,
        private ErrorHandler $errorHandler,
        private StateResetter $stateResetter,
        private SwooleServerRequestConverter $requestConverter,
        private SwooleEmitter $emitter = new SwooleEmitter(),
    ) {}

    public function start(): void
    {
        $this->application->start();
    }

    public function handle(Request $incoming, Response $outgoing): void
    {
        $response = null;
        try {
            $startTime = microtime(true);
            $request = $this->requestConverter->createFromSwoole($incoming)
                ->withAttribute('applicationStartTime', $startTime);
            // Swoole removes the Cookie header when it parses cookies.
            $cookies = $request->getCookieParams();
            if ($cookies !== [] && !$request->hasHeader('Cookie')) {
                $request = $request->withHeader(
                    'Cookie',
                    http_build_query($cookies, '', '; ', PHP_QUERY_RFC3986),
                );
            }

            try {
                $response = $this->application->handle($request);
            } catch (Throwable $throwable) {
                $response = $this->errorCatcher->process($request, new ThrowableHandler($throwable));
            }
            $this->emitter->emit($outgoing, $response, $request->getMethod() === 'HEAD');
        } catch (Throwable $throwable) {
            $this->errorHandler->handle($throwable);
            // Conversion or error rendering failed before emission began.
            if ($response === null) {
                $outgoing->status(500);
                $outgoing->end('Internal Server Error');
            }
        } finally {
            try {
                $this->application->afterEmit($response);
            } finally {
                $this->stateResetter->reset();
                gc_collect_cycles();
            }
        }
    }

    public function shutdown(): void
    {
        $this->application->shutdown();
    }
}
