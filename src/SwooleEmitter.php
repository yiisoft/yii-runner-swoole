<?php

declare(strict_types=1);

namespace Yiisoft\Yii\Runner\Swoole;

use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use RuntimeException;
use Throwable;
use Swoole\Http\Response;

use function in_array;
use function strpbrk;
use function strtolower;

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
        $bodyless = $status < 200 || in_array($status, [204, 205, 304], true);
        if ($isHead || $bodyless) {
            $this->sendHeaders($outgoing, $response);
            // Empty values suppress Swoole's automatic Content-Length: 0.
            if ($status !== 205) {
                $length = $status === 304 || !$bodyless ? $response->getHeaderLine('Content-Length') : '';
                $outgoing->header('Content-Length', $length);
            }
            $outgoing->end();
            return;
        }

        // Read before committing any success headers, including cookies.
        try {
            $body = $response->getBody();
            [$chunk, $streaming] = $this->prepare($body);
        } catch (Throwable $throwable) {
            $outgoing->status(500);
            $outgoing->end('Internal Server Error');
            throw $throwable;
        }

        $this->sendHeaders($outgoing, $response);
        if (!$streaming) {
            $outgoing->end($chunk);
            return;
        }

        try {
            while ($chunk !== '') {
                if (!$outgoing->write($chunk)) {
                    return;
                }
                $chunk = $this->readChunk($body);
            }
        } catch (Throwable $throwable) {
            // A partial response must not be marked complete.
            $outgoing->close();
            throw $throwable;
        }
        $outgoing->end();
    }

    private function sendHeaders(Response $outgoing, ResponseInterface $response): void
    {
        $reason = $response->getReasonPhrase();
        if (strpbrk($reason, "\r\n\0") !== false) {
            $reason = '';
        }
        $outgoing->status($response->getStatusCode(), $reason);
        foreach ($response->getHeaders() as $name => $values) {
            // Swoole selects framing based on whether we call end() or write().
            $header = strtolower($name);
            if ($header === 'transfer-encoding' || $header === 'content-length') {
                continue;
            }
            /** @psalm-suppress InvalidArgument Swoole 6 accepts an array of header values. */
            $outgoing->header($name, $values);
        }
    }

    /** @return array{string, bool} First bytes and whether more chunks should be read. */
    private function prepare(StreamInterface $body): array
    {
        if (!$body->isReadable()) {
            throw new RuntimeException('Response body is not readable.');
        }
        if ($body->isSeekable()) {
            $body->rewind();
        }
        $size = $body->getSize();
        if ($size !== null && $size <= 1_048_576) {
            return [$body->getContents(), false];
        }
        return [$this->readChunk($body), true];
    }

    private function readChunk(StreamInterface $body): string
    {
        if ($body->eof()) {
            return '';
        }
        $chunk = $body->read($this->chunkSize);
        if ($chunk === '' && !$body->eof()) {
            throw new RuntimeException('Response body stopped producing data before EOF.');
        }
        return $chunk;
    }
}
