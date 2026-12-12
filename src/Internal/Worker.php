<?php

declare(strict_types=1);

namespace Yiisoft\Yii\Runner\Swoole\Internal;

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
use function microtime;

/**
 * Runs the Yii application lifecycle and resets shared state after each request.
 *
 * @internal
 */
final readonly class Worker
{
    public function __construct(
        private Application $application,
        private ErrorCatcher $errorCatcher,
        private ErrorHandler $errorHandler,
        private StateResetter $stateResetter,
        private RequestConverter $requestConverter,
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
            $request = $this->requestConverter->convert($incoming)
                ->withAttribute('applicationStartTime', $startTime);
            try {
                $response = $this->application->handle($request);
            } catch (Throwable $throwable) {
                $response = $this->errorCatcher->process($request, new ThrowableHandler($throwable));
            }
            if (!$this->emitter->emit($outgoing, $response, $request->getMethod() === 'HEAD')) {
                $response = null;
            }
        } catch (Throwable $throwable) {
            $emissionStarted = $response !== null;
            $response = null;
            $this->errorHandler->handle($throwable);
            // Conversion or error rendering failed before emission began.
            if (!$emissionStarted) {
                $outgoing->status(500);
                $outgoing->end($incoming->server['request_method'] === 'HEAD' ? '' : 'Internal Server Error');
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
