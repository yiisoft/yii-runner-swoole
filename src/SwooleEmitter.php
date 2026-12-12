<?php

declare(strict_types=1);

namespace Yiisoft\Yii\Runner\Swoole;

use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Swoole\Http\Response;

use function in_array;
use function strpbrk;

/**
 * Sends PSR-7 responses through Swoole without buffering large or unsized streams in memory.
 */
final readonly class SwooleEmitter
{
    /**
     * @param int $chunkSize Number of bytes to read per write when streaming a response.
     */
    public function __construct(private int $chunkSize = 65_536)
    {
        if ($chunkSize < 1) {
            throw new InvalidArgumentException('Chunk size must be positive.');
        }
    }

    public function emit(Response $outgoing, ResponseInterface $response, bool $isHead = false): void
    {
        $status = $response->getStatusCode();
        $reason = $response->getReasonPhrase();
        if (strpbrk($reason, "\r\n\0") !== false) {
            $reason = '';
        }
        $outgoing->status($status, $reason);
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
            $chunk = $body->read($this->chunkSize);
            if ($chunk === '' || !$outgoing->write($chunk)) {
                break;
            }
        }
        $outgoing->end();
    }
}
