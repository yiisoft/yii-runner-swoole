<?php

declare(strict_types=1);

namespace Yiisoft\Yii\Runner\Swoole\Internal;

use Ilex\SwoolePsr7\SwooleServerRequestConverter;
use Psr\Http\Message\ResponseInterface;
use Swoole\Http\Request;
use Swoole\Http\Response;
use Throwable;
use Yiisoft\Di\StateResetter;
use Yiisoft\ErrorHandler\ErrorHandler;
use Yiisoft\ErrorHandler\Middleware\ErrorCatcher;
use Yiisoft\Yii\Http\Application;
use Yiisoft\Yii\Http\Handler\ThrowableHandler;

use function gc_collect_cycles;
use function in_array;
use function microtime;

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
            try {
                $response = $this->application->handle($request);
            } catch (Throwable $throwable) {
                $response = $this->errorCatcher->process($request, new ThrowableHandler($throwable));
            }
            $this->emit($outgoing, $response, $request->getMethod() === 'HEAD');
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

    private function emit(Response $outgoing, ResponseInterface $response, bool $isHead): void
    {
        $status = $response->getStatusCode();
        $outgoing->status($status);
        foreach ($response->getHeaders() as $name => $values) {
            /** @psalm-suppress InvalidArgument Swoole 6 accepts an array of header values. */
            $outgoing->header($name, $values);
        }
        if ($isHead || $status < 200 || in_array($status, [204, 205, 304], true)) {
            $outgoing->end();
            return;
        }

        $body = $response->getBody();
        if ($body->isSeekable()) {
            $body->rewind();
        }
        $size = $body->getSize();
        if ($size !== null && $size <= 1_048_576) {
            $outgoing->end($body->getContents());
            return;
        }
        while (!$body->eof()) {
            $chunk = $body->read(65_536);
            if ($chunk === '' || !$outgoing->write($chunk)) {
                break;
            }
        }
        $outgoing->end();
    }
}
