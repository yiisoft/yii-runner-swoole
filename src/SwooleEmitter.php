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

    /**
     * @return bool Whether Swoole completed the response. A rejected write closes the connection and returns false.
     * @throws Throwable If reading the response body fails. The emitter attempts a 500 response before sending
     * headers or closes the connection if streaming has started.
     */
    public function emit(Response $outgoing, ResponseInterface $response, bool $isHead = false): bool
    {
        $completed = $this->send($outgoing, $response, $isHead);
        if (!$completed) {
            // A full output buffer can reject a write while the client is still connected.
            $outgoing->close();
        }
        return $completed;
    }

    private function send(Response $outgoing, ResponseInterface $response, bool $isHead): bool
    {
        $status = $response->getStatusCode();
        $bodyless = $status < 200 || in_array($status, [204, 205, 304], true);
        if ($isHead || $bodyless) {
            if (!$this->sendHeaders($outgoing, $response)) {
                return false;
            }
            // Swoole 6.2 otherwise drops the length when the client accepts compression.
            if (!$response->hasHeader('Content-Encoding') && !$outgoing->header('Content-Encoding', '')) {
                return false;
            }
            // Empty values suppress Swoole's automatic Content-Length: 0.
            if ($status !== 205) {
                $length = $status === 304 || !$bodyless ? $response->getHeaderLine('Content-Length') : '';
                if (!$outgoing->header('Content-Length', $length)) {
                    return false;
                }
            }
            return $outgoing->end();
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

        if (!$this->sendHeaders($outgoing, $response)) {
            return false;
        }
        if (!$streaming) {
            return $outgoing->end($chunk);
        }

        try {
            while ($chunk !== '') {
                if (!$outgoing->write($chunk)) {
                    return false;
                }
                $chunk = $this->readChunk($body);
            }
        } catch (Throwable $throwable) {
            // A partial response must not be marked complete.
            $outgoing->close();
            throw $throwable;
        }
        return $outgoing->end();
    }

    private function sendHeaders(Response $outgoing, ResponseInterface $response): bool
    {
        $reason = $response->getReasonPhrase();
        if (strpbrk($reason, "\r\n\0") !== false) {
            $reason = '';
        }
        if (!$outgoing->status($response->getStatusCode(), $reason)) {
            return false;
        }
        foreach ($response->getHeaders() as $name => $values) {
            // Swoole selects framing based on whether we call end() or write().
            $name = (string) $name;
            $header = strtolower($name);
            if ($header === 'transfer-encoding' || $header === 'content-length') {
                continue;
            }
            // Swoole's compression logic reads the media type and encoding as strings.
            $value = match ($header) {
                'content-type', 'content-encoding' => $response->getHeaderLine($name),
                default => $values,
            };
            if (!$outgoing->header($name, $value)) {
                return false;
            }
        }
        return true;
    }

    /** @return array{string, bool} First bytes and whether more chunks should be read. */
    private function prepare(StreamInterface $body): array
    {
        if (!$body->isReadable()) {
            throw new RuntimeException('Response body is not readable.');
        }
        if ($body->isSeekable()) {
            $body->rewind();
            $size = $body->getSize();
            if ($size !== null && $size <= 1_048_576) {
                return [$body->getContents(), false];
            }
        }
        // Pipes and sockets can report a size of zero even when they have data.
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
